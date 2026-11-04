# School Virtual — Design

Date: 2026-11-04
Status: Draft — awaiting owner approval

## 1. Intent

A virtual school building for a real school. Teachers and students log in, enter
scheduled class rooms (like Discord voice channels), see and hear each other with
camera/mic, and the system records attendance in minutes. Leadership (principal,
head teachers) can see attendance for the people under them and export it to Excel.

It is built for the owner's own school and must actually work for live classes —
not a demo.

**Success looks like:** a teacher creates a room for a time slot, their students
see it unlock at the right time, everyone joins with camera/mic, and afterwards the
principal can pull an Excel sheet showing how many minutes each student was present.

## 2. Goals

- Login/logout for four roles: Principal, Head Teacher, Teacher, Student.
- A role hierarchy that controls who manages whom and who sees whose attendance.
- Scheduled video rooms, max **11 people** including teachers.
- In-room: camera on/off, mute, deafen, teacher screen share, raise hand, text chat.
- Attendance recorded as minutes in a room, plus site login/logout times.
- Attendance viewing with filters and **Export to Excel**.

## 3. Non-goals (for now)

- Rooms larger than 11 people.
- Student screen sharing.
- Grades, assignments, homework, file uploads, LMS features.
- Native mobile apps (the website should work in a mobile browser, but no app).
- Recording video of classes.
- Multiple schools in one install (single school only).

## 4. Anti-goals (failure even if it "works")

- Anyone other than an assigned teacher or assigned student getting into a room.
- Anyone seeing attendance they're not entitled to.
- Strangers self-signing up and gaining access without approval.
- Attendance minutes that are wrong (e.g. counting someone who closed the tab).

## 5. Tech stack (owner's choices + builder's defaults)

Decided by the owner:
- **Laravel** backend
- **Inertia.js + Vue 3** frontend (single Laravel app, session auth)

Builder's defaults (stated to and not rejected by the owner):
- **MySQL** database
- **LiveKit** for video/audio/screen share (LiveKit Cloud free tier to start, so
  no self-hosted media server). Laravel issues LiveKit join tokens only after its
  own permission check — this is where room access is enforced.
- **Laravel Reverb** for real-time events (chat, raise hand, presence lists) where
  LiveKit data channels aren't used.
- An Excel export library (e.g. `maatwebsite/excel`).
- Hosting: a single VPS running the Laravel app + Reverb; LiveKit is external.

## 6. Roles and hierarchy

```
Principal
 └── Head Teacher (a teacher promoted by the principal)
      └── Teacher (assigned under a head teacher by the principal)
           └── Student (assigned to a teacher by the head teacher)
```

| Action | Principal | Head Teacher | Teacher | Student |
|---|---|---|---|---|
| Create teacher accounts | ✅ | | | |
| Promote teacher → head teacher | ✅ | | | |
| Assign teachers to a head teacher | ✅ | | | |
| Create student accounts | ✅ | ✅ | ✅ | (self-signup) |
| Approve pending student signups | ✅ | ✅ (own group) | ✅ (own students) | |
| Assign students to a teacher | ✅ | ✅ (own teachers) | | |
| Create/edit rooms | ✅ (any) | | ✅ (own) | |
| Enter a room | ✅ any* | | ✅ own rooms | ✅ assigned rooms, in time window |
| See attendance of | everyone | own teachers + their students | own students | — |

Owner's rule: **every management feature is also available to the principal.**

\* Builder's call: the principal can enter any room (for supervision). Head
teachers do not enter rooms unless they are also the room's teacher.

Builder's call: a head teacher is still a teacher — they can have their own
students and rooms. A user has one role at a time; head teacher implies teacher
abilities.

## 7. Accounts and login

- **Staff** (principal, head teachers, teachers) log in with **email + password**.
  Principal account is created by a seeder/command on install.
- **Students** log in with their **school-issued ID number + password**. The ID is
  **unique** and required (every student already has one).
- **Students can be created two ways** (owner's decision): self-signup, or created
  by a teacher / head teacher / principal.
- **Self-signup:** student enters ID, first name, last name, password. Account is
  **pending** until approved by a teacher, head teacher, or principal, who also
  assigns them to a teacher. Pending students cannot log in to rooms.
- **Duplicate checks:**
  - Duplicate ID → blocked.
  - Same first + last name as an existing student → shown as a **warning**
    ("A student named Maria Santos already exists — same person?"), not blocked,
    because two real students can share a name. (Owner raised name uniqueness;
    the ID number is the true unique key.)
- Password reset for students: staff can reset a student's password (students may
  not have email). Staff use normal email reset. *Builder's call.*

## 8. Rooms

- Created by a **teacher** (or principal) for their own students.
- Fields: name, assigned teacher(s), selected students, schedule.
- **Schedule (builder's guess, accepted):** repeats on chosen weekdays with a time
  range, e.g. Mon/Wed/Fri 08:00–09:00. Timezone = school timezone (app config).
- **Capacity:** 11 people total. Teacher picks which of their students are in the
  room so the room's roster never exceeds the cap. If 11 are already inside, the
  next person sees "Room full".
- **Multiple teachers per room** are allowed (mockup shows two), all must be
  teachers the students belong to or co-assigned by the principal. *Builder's call:*
  a room has one owner teacher and optional co-teachers.
- **Locking:** students see all their rooms in a list; a room shows **locked with a
  countdown** until its time window opens. Enforced server-side when issuing the
  LiveKit token.
- **Teachers can enter their own room anytime** (to set up early).
- **When the window ends**, students are removed automatically and their minutes
  stop counting. Teachers may stay.

### Room list (before entering)

A simple list of rooms the user can access, showing each room's schedule, lock
state, and who is currently inside.

## 9. Inside a room (layout B, approved via mockup)

- **Stage on top:** teachers as large tiles; active speaker gets a green outline.
- **Grid below:** students as smaller tiles (up to 10). Tile shows camera or name
  when camera is off, plus mute / deafened / hand-raised icons.
- **Chat panel on the right:** room text chat; teacher names highlighted; the top of
  the panel lists raised hands in order.
- **Bottom bar:** Mute, Deafen, Camera, Share screen (teachers only), Raise hand,
  Leave. Header shows room name, schedule, and time remaining.
- **Screen share:** **teachers only.** When active, the share takes the stage and
  teachers shrink into the tile row.
- **Deafen** = stop hearing everyone (also mutes own mic, Discord-style).
- **Teacher controls (builder's guesses, accepted):** a teacher can mute a student and
  lower a hand, but cannot turn on a student's camera. Teachers can delete chat
  messages.
- **Chat is saved** so it can be reviewed later.

## 10. Attendance

Two records (owner confirmed both):

1. **Site sessions:** login time and logout time (or session expiry) per user.
2. **Room presence:** each join/leave of a room, with **minutes in the room**.
   Minutes are summed per person, per room, per day.

Accuracy rules (builder's): presence is driven by the media server's
participant joined/left events (LiveKit webhooks), not just the browser, so closed
tabs and lost connections end the interval. Reconnects within the same day add a
new interval; time is clipped to the room's scheduled window for students.

### Attendance page

- Table: name, ID number, role, room, date, joined, left, **total minutes**, and
  **minutes present / minutes scheduled** (e.g. 52 / 60).
- Filters: date range, room, teacher, role.
- Separate tab for site login/logout history.
- Visibility follows the hierarchy table in §6.
- **Export to Excel** exports exactly the filtered view (so a filtered month is a
  monthly report).

## 11. Left to the builder

- Database schema, migrations, model names.
- UI styling, colours, component library (keep it clean; dark room UI like mockup).
- Exactly how chat/hand-raise are transported (Reverb vs LiveKit data messages),
  as long as chat is persisted.
- Test strategy, deployment scripts.
- Admin screens' layout for creating/assigning users.

## 12. Calls made after builder review (builder's calls, owner to check)

- **Absent students appear in attendance.** Every rostered student gets an expected
  session for each scheduled occurrence; no-shows show as **0 / 60**. Students added
  to a room mid-term are expected only from the date they were added.
- **Schedules have a start date and end date** (e.g. the term). A teacher can
  **cancel a single occurrence** (holiday) — cancelled occurrences don't count as
  scheduled minutes. One-off extra sessions are a later feature.
- **Self-signup:** the student **picks their teacher** on the signup form; that
  teacher (plus that teacher's head teacher and the principal) sees the pending
  request. A pending student can log in but only sees a "waiting for approval" page.
- **Principal as observer doesn't count toward the 11 cap.** The roster cap (teachers
  + students ≤ 11) is enforced when building the room; the principal can always join
  on top and appears as a small "Principal observing" badge, not a grid tile.
- Deactivating users and school-year rollover: deactivate (not delete) so past
  attendance stays intact.

- **A student can have several teachers** (e.g. one per subject). Student↔teacher is
  many-to-many. "Own students" = students linked to that teacher; a head teacher
  sees students linked to any of their teachers. A student sees rooms from all of
  their teachers. Head teachers can link a student to one or more of their teachers.
- **Scale:** assumed small-to-medium. Start on LiveKit Cloud free tier; if monthly
  minutes run out, switch to a paid plan or self-hosted LiveKit — the app only needs
  a LiveKit URL + API key/secret in `.env`, so switching is configuration, not code.
- **Privacy:** no consent step for now. Chat and login history are kept indefinitely;
  a retention setting can be added later if the school needs one.

## 13. Open questions

None. Owner to review the "builder's calls" marked throughout and in §12.
