# School Virtual Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A Laravel + Inertia/Vue 3 virtual school where four roles log in, enter scheduled LiveKit video rooms (max 11), chat, raise hands, and leadership views/exports minute-level attendance.

**Architecture:** One Laravel app (Vue starter kit, Inertia). Laravel owns all permission decisions; the browser only gets a LiveKit join token after a server check. LiveKit webhooks are the source of truth for room presence. Reverb carries chat and raise-hand events. Attendance is computed from schedule occurrences × presence intervals, so no-shows appear as 0 minutes.

**Tech Stack:** Laravel (latest from installer) + Vue starter kit (Inertia, Vue 3, TypeScript, Tailwind), Pest, SQLite (local/tests) / MySQL (prod), `agence104/livekit-server-sdk` ^1.3, `livekit-client` (npm), Laravel Reverb + `laravel-echo`/`pusher-js`, `maatwebsite/excel`.

**Spec:** `docs/superpowers/specs/2026-11-04-school-virtual-design.md`

## Global Constraints

- Roles exactly: `principal`, `head_teacher`, `teacher`, `student`. Head teacher has all teacher abilities.
- Room cap: **11** people (teachers + rostered students). Principal observer does **not** count.
- Students log in with **school ID number** (unique, required) + password. Staff log in with email + password.
- Duplicate student ID → blocked. Duplicate first+last name → warning only.
- Self-signup students are `pending` until approved; pending users see only a "waiting for approval" page.
- Users are deactivated, never deleted.
- Screen share: teachers only (enforced in LiveKit token grants, not just UI).
- Students may only be in a room during its scheduled window; teachers anytime; principal anytime.
- Attendance minutes for students are clipped to the scheduled window.
- All times in `config('app.timezone')` — set `APP_TIMEZONE=Asia/Manila` default in `.env.example` (changeable).
- Every management action available to the principal.
- No raw `env()` outside config; LiveKit keys in `config/livekit.php` (`url`, `api_key`, `api_secret`).

## Review Focus

1. **Student joins via a stale room page after the window closed** → join endpoint must refuse (403) even if UI showed it open. Test in Task 11.
2. **Tab closed / network drop without clicking Leave** → interval closed by LiveKit `participant_left` webhook; open intervals with no webhook closed at window end by enforcement command. Tests in Tasks 12 & 13.
3. **Same student reconnects several times in one class** → multiple intervals summed, overlap not double counted, capped at scheduled minutes. Test in Task 16.
4. **Teacher tries to view/act on another teacher's student by changing an ID in the URL** → 403. Tests in Tasks 5, 7, 17.
5. **12th person joins a full room at the same moment** → capacity checked against live open presences + issued-but-unjoined is acceptable risk; join returns 409 "Room full" when live count ≥ 11. Test in Task 11.

---

## File Structure

```
app/Enums/Role.php, UserStatus.php
app/Models/User.php (modify), Room.php, RoomCancellation.php, RoomPresence.php, SiteSession.php, ChatMessage.php
app/Services/Hierarchy.php            — who sees/manages whom (single source of truth)
app/Services/RoomSchedule.php         — window/occurrence math for one room
app/Services/RoomAccess.php           — can user join now? capacity
app/Services/LiveKit/TokenFactory.php — LiveKit JWT creation
app/Services/LiveKit/RoomControl.php  — wraps RoomServiceClient (remove/mute)
app/Services/AttendanceReport.php     — rows for viewer + filters
app/Http/Controllers/Auth/*           — student-ID login, signup (modify starter kit)
app/Http/Controllers/Admin/StaffController.php, StudentController.php
app/Http/Controllers/RoomController.php, RoomJoinController.php, RoomCancellationController.php
app/Http/Controllers/LiveKitWebhookController.php
app/Http/Controllers/ChatController.php, HandController.php, RoomModerationController.php
app/Http/Controllers/AttendanceController.php
app/Http/Middleware/EnsureActive.php, TrackSiteSession.php, EnsureRole.php
app/Listeners/RecordLogin.php, RecordLogout.php
app/Console/Commands/MakePrincipal.php, EnforceRoomWindows.php, CloseStaleSessions.php
app/Events/ChatMessageSent.php, ChatMessageDeleted.php, HandChanged.php
app/Exports/AttendanceExport.php, LoginHistoryExport.php
resources/js/pages/{Auth/*, Pending.vue, Admin/Staff/*, Admin/Students/*, Rooms/Index.vue, Rooms/Form.vue, Rooms/Live.vue, Attendance/Index.vue}
resources/js/components/room/{StageTile.vue, StudentTile.vue, ControlBar.vue, ChatPanel.vue}
resources/js/composables/useLiveRoom.ts
routes/web.php, routes/channels.php, routes/console.php
```

---

# Phase 1 — Foundation

### Task 1: Scaffold the app

**Files:** whole Laravel skeleton at repo root; keep existing `docs/`, `.gitignore` (merge `.superpowers/` into Laravel's `.gitignore`).

- [ ] **Step 1:** `cd /private/tmp/claude-501/-Users-tim/e5a52690-17ce-4124-85aa-b9ce720d80fe/scratchpad && laravel new sv-skel --vue --pest --database=sqlite --npm --no-interaction`
- [ ] **Step 2:** Copy everything (incl. dotfiles, excluding `.git`) from `sv-skel/` into `/Users/tim/school-virtual/`; append `.superpowers/` to `.gitignore`.
- [ ] **Step 3:** Set `APP_NAME="School Virtual"`, `APP_TIMEZONE=Asia/Manila` in `.env` and `.env.example`; make `config/app.php` timezone read `env('APP_TIMEZONE','UTC')`.
- [ ] **Step 4:** Run `php artisan test` → all starter tests PASS; `npm run build` → success.
- [ ] **Step 5:** Commit `chore: scaffold Laravel Vue starter kit`.

### Task 2: Roles, statuses, users schema  ⚠️ risk: migration/auth

**Files:** Create `app/Enums/Role.php`, `app/Enums/UserStatus.php`, migration `add_school_fields_to_users_table`, migration `create_student_teacher_table`; Modify `app/Models/User.php`, `database/factories/UserFactory.php`; Test `tests/Unit/UserModelTest.php`.

**Interfaces — Produces:**
- `enum Role: string { Principal='principal'; HeadTeacher='head_teacher'; Teacher='teacher'; Student='student'; public function isStaff(): bool; public function teaches(): bool /* teacher|head_teacher */ ; public function label(): string }`
- `enum UserStatus: string { Active='active'; Pending='pending'; Deactivated='deactivated' }`
- `users` columns: `first_name`, `last_name`, `role` (string, default student), `status` (default active), `student_id` (string, nullable, unique), `head_teacher_id` (nullable FK users, nullOnDelete), `email` becomes **nullable** (students may lack email), keep `name` as accessor `full_name` (drop `name` column; update starter-kit forms to first/last).
- Pivot `student_teacher(student_id FK users, teacher_id FK users, timestamps, unique pair)`.
- `User` casts role/status; relations: `headTeacher(): BelongsTo`, `teachersUnder(): HasMany` (users where head_teacher_id = id), `teachers(): BelongsToMany` (student→teacher), `students(): BelongsToMany` (teacher→student); scopes `role(Role)`, `active()`; helpers `isPrincipal()`, `isHeadTeacher()`, `teaches()`, `isStudent()`.
- Factory states: `principal()`, `headTeacher()`, `teacher()`, `student()` (student sets unique `student_id` and null email), `pending()`, `deactivated()`.

- [ ] **Step 1: Failing tests** in `tests/Unit/UserModelTest.php`:
  - `it('links students to many teachers')` — student attached to two teachers; `$student->teachers` count 2; `$teacher->students` contains student.
  - `it('groups teachers under a head teacher')` — `$ht->teachersUnder` contains teacher.
  - `it('enforces unique student_id')` — second create with same `student_id` throws `QueryException`.
  - `it('builds full_name')` — `'Maria Santos'`.
- [ ] **Step 2:** `php artisan test --filter=UserModelTest` → FAIL.
- [ ] **Step 3:** Implement enums, migrations, model, factory; fix starter-kit registration/profile to use first/last name so existing tests compile.
- [ ] **Step 4:** `php artisan test` → all PASS.
- [ ] **Step 5:** Commit `feat: roles, statuses and student-teacher links`.

### Task 3: Login, signup, pending, principal command  ⚠️ risk: auth

**Files:** Modify starter-kit login request/controller (`app/Http/Requests/Auth/LoginRequest.php`), register controller, `resources/js/pages/auth/Login.vue`, `Register.vue`; Create `app/Http/Middleware/EnsureActive.php`, `resources/js/pages/Pending.vue`, `app/Console/Commands/MakePrincipal.php`, route `GET /signup/name-check`; Test `tests/Feature/Auth/SchoolAuthTest.php`.

**Interfaces — Produces:**
- Login form field `login` (email OR student ID) + `password`. If value contains `@` → match `email`; else match `student_id`.
- Deactivated users: login fails with message `"This account has been deactivated."`.
- Middleware alias `active`: pending users redirected to `route('pending')` (`GET /pending`, renders `Pending.vue`, "Your account is waiting for approval."); all app routes use `['auth','verified'?,'active']` — **drop email verification requirement** (students have no email).
- Register (students only): `student_id`, `first_name`, `last_name`, `teacher_id` (must be active user with role teacher/head_teacher), `password` + confirmation → creates `role=student,status=pending`, attaches teacher, logs in → redirected to pending.
- `GET /signup/name-check?first_name=&last_name=` → `{exists: bool}` (case-insensitive); public, throttled `throttle:20,1`; Register.vue shows warning text `A student named {first} {last} already exists — is this the same person?` but still allows submit.
- Register page receives prop `teachers: {id, full_name}[]` (active teaching staff).
- `php artisan school:make-principal {email} {first} {last}` prompts for password (secret), creates active principal.

- [ ] **Step 1: Failing tests:**
  - student logs in with `student_id` → authenticated; staff with email → authenticated.
  - deactivated user → `assertGuest()`, error on `login`.
  - signup with existing `student_id` → validation error `student_id`.
  - signup creates pending student linked to chosen teacher; GET `/dashboard` redirects to `/pending`.
  - signup with `teacher_id` of a student user → validation error.
  - `name-check` returns `exists: true` for `maria SANTOS` when Maria Santos exists.
  - `school:make-principal` creates user with role principal (use `expectsQuestion` for password).
- [ ] **Step 2:** run → FAIL.  **Step 3:** implement.  **Step 4:** `php artisan test` → PASS.
- [ ] **Step 5:** Commit `feat: student-ID login, pending signup, principal command`.

### Task 4: Site session tracking  ⚠️ risk: migration

**Files:** migration `create_site_sessions_table`, `app/Models/SiteSession.php`, `app/Listeners/RecordLogin.php`, `RecordLogout.php`, `app/Http/Middleware/TrackSiteSession.php`, `app/Console/Commands/CloseStaleSessions.php`, `routes/console.php`; Test `tests/Feature/SiteSessionTest.php`.

**Interfaces — Produces:** `site_sessions(id, user_id, session_key string, logged_in_at, last_seen_at, logged_out_at nullable, ended_by enum logout|expired)`. Login event → new row, store id in session `site_session_id`. Middleware (web group, authenticated) updates `last_seen_at` at most once per minute. Logout event → set `logged_out_at=now, ended_by=logout`. `sessions:close-stale` (scheduled every 5 min) closes rows with `last_seen_at < now - config('session.lifetime') minutes`, setting `logged_out_at = last_seen_at, ended_by=expired`.

- [ ] **Step 1: Failing tests:** login creates open row; logout closes it with `logout`; stale row (last_seen 3h ago, lifetime 120) closed by command with `logged_out_at == last_seen_at`.
- [ ] **Steps 2–4:** fail → implement → `php artisan test` PASS.
- [ ] **Step 5:** Commit `feat: record site login/logout sessions`.

# Phase 2 — Hierarchy & Management

### Task 5: Hierarchy service  ⚠️ risk: permissions

**Files:** `app/Services/Hierarchy.php`, `app/Http/Middleware/EnsureRole.php` (alias `role:principal,head_teacher`); Test `tests/Unit/HierarchyTest.php`.

**Interfaces — Produces** (all take the acting `User $viewer`):
- `visibleUserIds(User $viewer): Collection<int>` — principal: all users; head teacher: self + `teachersUnder` + students linked to self or any of those teachers; teacher: self + own students; student: self only.
- `canViewAttendanceOf(User $viewer, User $target): bool` — target id in `visibleUserIds`, with rule: teacher may not see other teachers; head teacher may not see principal or other head teachers.
- `manageableStudentIds(User $viewer): Collection<int>` — principal: all students; HT: students of self+teachersUnder; teacher: own students.
- `assignableTeacherIds(User $viewer): Collection<int>` — principal: all teaching staff; HT: self + teachersUnder; teacher: self.
- `canManageStudent(User $viewer, User $student): bool`.

- [ ] **Step 1: Failing tests** with fixture: principal P; HT A with teacher T1; HT B with teacher T2; student S1 (T1), S2 (T2), S3 (T1 and T2).
  - P sees all; A sees {A,T1,S1,S3}, not B/T2/S2/P; T1 sees {T1,S1,S3}, not A; S1 sees only S1.
  - `canManageStudent(T1,S2)` false; `(A,S3)` true; `assignableTeacherIds(A)` = {A,T1}.
- [ ] **Steps 2–4:** fail → implement → PASS.  **Step 5:** Commit `feat: hierarchy visibility rules`.

### Task 6: Staff management (principal)  ⚠️ risk: permissions

**Files:** `app/Http/Controllers/Admin/StaffController.php`, `resources/js/pages/Admin/Staff/Index.vue`, `Form.vue`, routes under `role:principal` prefix `/admin/staff`; Test `tests/Feature/Admin/StaffTest.php`.

**Interfaces — Produces routes:** `GET /admin/staff` (list teachers & head teachers with head teacher name, status), `POST /admin/staff` (first,last,email unique,password,role teacher|head_teacher, head_teacher_id nullable), `PUT /admin/staff/{user}` (same fields; promoting/demoting; demoting a head teacher nulls their teachers' `head_teacher_id`), `POST /admin/staff/{user}/deactivate`, `POST /admin/staff/{user}/activate`. `head_teacher_id` must reference role head_teacher; a head teacher has null `head_teacher_id`.

- [ ] **Step 1: Failing tests:** principal creates teacher → 302, row exists; head teacher POST → 403; teacher assigned to a non-head-teacher id → validation error; deactivate sets status and user can no longer log in; demote clears subordinates.
- [ ] **Steps 2–4**, **Step 5:** Commit `feat: principal staff management`.

### Task 7: Student management  ⚠️ risk: permissions/auth

**Files:** `app/Http/Controllers/Admin/StudentController.php`, `resources/js/pages/Admin/Students/Index.vue`, `Form.vue`, routes `role:principal,head_teacher,teacher` prefix `/admin/students`; Test `tests/Feature/Admin/StudentTest.php`.

**Interfaces — Produces:** `GET /admin/students` (manageable students + pending tab, `?status=pending`), `POST /admin/students` (student_id unique, first,last, password, `teacher_ids[]` ⊆ `assignableTeacherIds(viewer)`, created `active`; response includes duplicate-name warning via the same `name-check` used in Task 3 on the form), `PUT /admin/students/{student}` (names, `teacher_ids[]` — only HT/principal may change links; teachers' edits ignore/forbid `teacher_ids`), `POST /admin/students/{student}/approve` (`teacher_ids[]` optional, sets active), `POST /admin/students/{student}/reset-password` (`password`), `POST /admin/students/{student}/deactivate|activate`. All guarded by `Hierarchy::canManageStudent` (pending students count as manageable by the teacher they picked, that teacher's HT, and principal).

- [ ] **Step 1: Failing tests:** T1 creates student linked to T1 ✓; T1 creating with `teacher_ids=[T2]` → 422; T1 approving S2 (T2's) → 403; A approves pending student who picked T1 ✓ → status active; T1 PUT with `teacher_ids` changes nothing → 403; reset-password lets student log in with new password.
- [ ] **Steps 2–4**, **Step 5:** Commit `feat: student management and approvals`.
- [ ] **Phase 2 boundary → phase-batch review.**

# Phase 3 — Rooms & Schedules

### Task 8: Rooms schema + CRUD  ⚠️ risk: migration

**Files:** migrations `create_rooms_table`, `create_room_user_table`, `create_room_cancellations_table`; models `Room`, `RoomCancellation`; `app/Http/Controllers/RoomController.php`; `resources/js/pages/Rooms/Form.vue`; Test `tests/Feature/RoomCrudTest.php`.

**Interfaces — Produces:**
- `rooms(id, name, owner_id FK users, weekdays json  /* ints 1=Mon..7=Sun, ISO */, start_time time, end_time time, starts_on date, ends_on date, livekit_name string unique /* "room-{id}-{random8}" */, timestamps)`.
- `room_user(room_id, user_id, role enum teacher|student, added_on date, unique pair)`.
- `room_cancellations(room_id, date, unique pair)`.
- `Room` relations: `owner()`, `teachers()`, `students()` (both via `room_user` filtered by pivot role, `withPivot('added_on')`), `cancellations()`. `Room::CAPACITY = 11`.
- Routes (`role:principal,head_teacher,teacher`): `GET /rooms/create`, `POST /rooms`, `GET /rooms/{room}/edit`, `PUT /rooms/{room}`, `DELETE /rooms/{room}` (only if no presences; else 422).
- Validation: `end_time > start_time`; `ends_on >= starts_on`; `weekdays` non-empty subset 1..7; `co_teacher_ids ⊆ assignableTeacherIds` (principal: any teacher); `student_ids ⊆ manageableStudentIds(owner)` (for principal: students of any listed teacher); `1 + count(co_teachers) + count(students) <= 11` → error message `"A room can hold at most 11 people including teachers."`. Owner auto-added as teacher. Editing: only owner or principal. New students get `added_on = today`.

- [ ] **Step 1: Failing tests:** teacher creates room with 10 own students ✓; 11 students → 422 with that message; foreign student → 422; non-owner teacher edit → 403; principal edit ✓; adding student later stores today's `added_on`.
- [ ] **Steps 2–4**, **Step 5:** Commit `feat: rooms with schedules and rosters`.

### Task 9: Room schedule logic + cancellations

**Files:** `app/Services/RoomSchedule.php`, `app/Http/Controllers/RoomCancellationController.php`; Test `tests/Unit/RoomScheduleTest.php`, `tests/Feature/RoomCancellationTest.php`.

**Interfaces — Produces:** `new RoomSchedule(Room $room)` with:
- `windowOn(CarbonImmutable $date): ?array{start: CarbonImmutable, end: CarbonImmutable}` — null if weekday not included, outside starts_on..ends_on, or cancelled.
- `currentWindow(CarbonImmutable $at): ?array` — window containing `$at` (`start <= at < end`).
- `nextOpening(CarbonImmutable $at): ?CarbonImmutable` — next window start after `$at`, searching up to `ends_on`.
- `occurrencesBetween(CarbonImmutable $from, CarbonImmutable $to): Collection<array{date: string Y-m-d, start, end}>`.
- Routes (owner/principal): `POST /rooms/{room}/cancellations {date}` (must be a scheduled date), `DELETE /rooms/{room}/cancellations/{date}`.

- [ ] **Step 1: Failing tests** (room Mon/Wed/Fri 08:00–09:00, 2026-11-02..2026-11-30): Wed 08:30 inside; Wed 09:00 outside (end exclusive); Tue → null; nextOpening from Tue 10:00 = Wed 08:00; cancel Wed 11-04 → `windowOn` null and nextOpening skips to Fri; occurrencesBetween Nov 2–8 = 3 (2 if Wed cancelled); after ends_on → nextOpening null.
- [ ] **Steps 2–4**, **Step 5:** Commit `feat: room schedule windows and cancellations`.

### Task 10: Room list page

**Files:** `RoomController@index`, `resources/js/pages/Rooms/Index.vue`; make `/dashboard` redirect to `/rooms`; add nav links (Rooms, Students, Staff [principal], Attendance [staff]) to starter-kit sidebar; Test `tests/Feature/RoomIndexTest.php`.

**Interfaces — Produces:** `GET /rooms` → prop `rooms: {id, name, schedule_label, is_open: bool, opens_at: ISO|null, closes_at: ISO|null, can_enter: bool, can_edit: bool, occupants: string[] /* full names with open presence (Task 12 model; empty until then — read from RoomPresence where left_at null) */}[]`. Visible rooms: student → rooms where they are rostered; teacher → rooms they teach; HT → rooms they teach; principal → all. `can_enter` for students = active && is_open; teachers/principal = true. Vue shows lock icon + live countdown (`opens_at`) for locked rooms and polls `router.reload({only:['rooms']})` every 30s.

> Note: `RoomPresence` migration/model are created **in this task** (`room_presences(id, room_id, user_id, livekit_identity, joined_at, left_at nullable, timestamps)`) so the list can read it; Task 12 writes to it. ⚠️ migration.

- [ ] **Step 1: Failing tests:** student sees only rostered rooms; at Wed 08:30 (use `travelTo`) `is_open` true / `can_enter` true; at Tue `can_enter` false with `opens_at` = next Wed 08:00; teacher `can_enter` true when closed; occupants lists a user with open presence.
- [ ] **Steps 2–4**, **Step 5:** Commit `feat: room list with lock and countdown`.
- [ ] **Phase 3 boundary → phase-batch review.**

# Phase 4 — Live Rooms

### Task 11: Join check + LiveKit token  ⚠️ risk: security

**Files:** `config/livekit.php`, `.env.example` (`LIVEKIT_URL`, `LIVEKIT_API_KEY`, `LIVEKIT_API_SECRET`), `app/Services/RoomAccess.php`, `app/Services/LiveKit/TokenFactory.php`, `app/Http/Controllers/RoomJoinController.php`; Test `tests/Feature/RoomJoinTest.php`, `tests/Unit/TokenFactoryTest.php`. `composer require agence104/livekit-server-sdk:^1.3`.

**Interfaces — Produces:**
- `RoomAccess::check(User $user, Room $room, CarbonImmutable $at): AccessResult` where `AccessResult` is a readonly class `{bool $allowed; ?string $reason /* 'not_assigned'|'locked'|'full'|'inactive' */; bool $observer}`. Rules: inactive/pending → `inactive`; principal → allowed, observer=true (unless also rostered teacher); rostered teacher → allowed anytime; rostered student → `locked` unless `RoomSchedule::currentWindow($at)`; others → `not_assigned`. Capacity: count of distinct users with open `RoomPresence` in room excluding principal observers; if `>= 11` and user not already present → `full`.
- `TokenFactory::make(User $user, Room $room, bool $observer, bool $isTeacher): string` — identity `"u{$user->id}"`, name full_name, metadata JSON `{role, observer, user_id}`, grant: roomJoin, room=`livekit_name`, canSubscribe true, canPublish `!$observer`, canPublishSources teacher ⇒ `[camera, microphone, screen_share, screen_share_audio]`, student ⇒ `[camera, microphone]`, canPublishData true, canUpdateOwnMetadata false; TTL 10 min (token only for joining).
- `POST /rooms/{room}/join` → 200 `{token, url, identity, observer, closes_at}`; 403 `{reason}` for not_assigned/locked/inactive; 409 `{reason:'full'}`.
- `GET /rooms/{room}` → Inertia `Rooms/Live` with room props (name, schedule, closes_at, is_teacher, user identity) — 403 when `check()` denies with not_assigned/inactive (locked students redirected to `/rooms` with flash).

- [ ] **Step 1: Failing tests:** student join at Wed 08:30 → 200 with token (decode JWT with `firebase/php-jwt` or SDK: `video.canPublishSources` excludes `screen_share`); same at Wed 09:00 → 403 `locked`; unrostered student → 403 `not_assigned`; teacher on Tue → 200 and sources include `screen_share`; principal → 200 `observer:true`, `canPublish` false; 11 open presences → student 409 `full`; principal still 200 when 11 present; pending student → 403 `inactive`.
- [ ] **Steps 2–4**, **Step 5:** Commit `feat: server-checked LiveKit join tokens`.
- [ ] **Risk-point review (immediate).**

### Task 12: LiveKit webhook → presence  ⚠️ risk: security

**Files:** `app/Http/Controllers/LiveKitWebhookController.php`, `app/Models/RoomPresence.php` (from Task 10), route `POST /livekit/webhook` (exclude from CSRF in `bootstrap/app.php`); Test `tests/Feature/LiveKitWebhookTest.php`.

**Interfaces — Produces:** Verify with SDK `WebhookReceiver(api_key, api_secret)->receive($body, $authHeader)`; invalid → 401. Events:
- `participant_joined` → find room by `livekit_name`, user by identity `u{id}`; create presence `joined_at = event createdAt`, unless an open one exists for same identity (idempotent).
- `participant_left` → close latest open presence for that room+user with `left_at = createdAt`.
- `room_finished` → close all open presences in room.
- Unknown rooms/identities → 200 ignored. Principal observer presences stored too (metadata observer) with column `observer bool` (add to Task 10 migration if absent via new migration here).

- [ ] **Step 1: Failing tests** (bind a fake receiver via container interface `App\Services\LiveKit\WebhookVerifier` with method `verify(string $body, ?string $auth): array` — real impl wraps SDK): bad signature → 401; joined creates presence; duplicate joined no second row; left closes; room_finished closes all.
- [ ] **Steps 2–4**, **Step 5:** Commit `feat: LiveKit webhooks drive room presence`.
- [ ] **Risk-point review (immediate).**

### Task 13: Window enforcement + teacher moderation

**Files:** `app/Services/LiveKit/RoomControl.php` (interface + SDK impl bound in `AppServiceProvider`), `app/Console/Commands/EnforceRoomWindows.php` (`rooms:enforce-windows`, schedule everyMinute), `app/Http/Controllers/RoomModerationController.php`; Test `tests/Feature/EnforceRoomWindowsTest.php`, `tests/Feature/RoomModerationTest.php`.

**Interfaces — Produces:**
- `interface RoomControl { removeParticipant(string $room, string $identity): void; muteParticipant(string $room, string $identity): void; }` — SDK impl: `RoomServiceClient::removeParticipant`, mute = list participant tracks and `mutePublishedTrack` for microphone track.
- Command: for each open student presence whose room has no `currentWindow(now)` → `removeParticipant`, set `left_at = min(now, window end of joined day)`. Also close **any** open presence older than 12 h (safety net for missing webhooks).
- `POST /rooms/{room}/participants/{user}/mute` — room teacher or principal only; target must be rostered student → calls `muteParticipant`; 204.

- [ ] **Step 1: Failing tests** (fake `RoomControl` recording calls): at Wed 09:01 open student presence → removed + `left_at` = 09:00; teacher presence untouched; 13 h old presence closed; teacher mutes own student → fake called; student calling mute → 403; teacher muting another room's student → 403.
- [ ] **Steps 2–4**, **Step 5:** Commit `feat: enforce room windows and teacher mute`.

### Task 14: Chat + raise hand (Reverb)  ⚠️ risk: security (channel auth), migration

**Files:** `php artisan install:broadcasting --reverb` (non-interactive; installs Reverb, Echo); migration `create_chat_messages_table`; `app/Models/ChatMessage.php`; `app/Events/ChatMessageSent.php`, `ChatMessageDeleted.php`, `HandChanged.php`; `app/Http/Controllers/ChatController.php`, `HandController.php`; `routes/channels.php`; Test `tests/Feature/ChatTest.php`, `tests/Feature/HandTest.php`, `tests/Feature/ChannelAuthTest.php`.

**Interfaces — Produces:**
- `chat_messages(id, room_id, user_id, body text ≤ 1000, deleted_at softDeletes, deleted_by nullable, timestamps)`.
- Private channel `room.{roomId}` authorized iff `RoomAccess::check(user, room, now)->allowed`.
- `GET /rooms/{room}/messages` → last 100 non-deleted `{id, user_id, name, is_teacher, body, created_at}`; `POST /rooms/{room}/messages {body}` → 201 + broadcast `ChatMessageSent` (`broadcastAs: 'chat.sent'`); `DELETE /rooms/{room}/messages/{message}` → room teacher/principal only, soft-deletes + `ChatMessageDeleted` (`chat.deleted`, `{id}`). Both require `check()->allowed`.
- Hands stored in cache key `room:{id}:hands` → ordered list `{user_id, name, raised_at}`. `POST /rooms/{room}/hand` (self raise), `DELETE /rooms/{room}/hand/{user}` (self, or teacher/principal lowering anyone) → broadcast `HandChanged` (`hand.changed`, full ordered list). `GET /rooms/{room}/hands` → list.

- [ ] **Step 1: Failing tests:** (`Event::fake()`) rostered student posts → 201, event dispatched; student posting to locked room → 403; teacher deletes → soft deleted & event; student deleting other's message → 403; hand raise order preserved; student lowering another's hand → 403; channel auth: unrostered user denied on `/broadcasting/auth` for `private-room.{id}`.
- [ ] **Steps 2–4**, **Step 5:** Commit `feat: room chat and raise hand over Reverb`.
- [ ] **Risk-point review (immediate).**

### Task 15: Live room UI

**Files:** `npm i livekit-client`; `resources/js/composables/useLiveRoom.ts`; `resources/js/pages/Rooms/Live.vue`; `resources/js/components/room/StageTile.vue`, `StudentTile.vue`, `ControlBar.vue`, `ChatPanel.vue`; Test: `npm run build` + `vue-tsc` type check (`npm run types` if starter kit defines it, else `npx vue-tsc --noEmit`), and a Pest browser-less smoke test that `GET /rooms/{room}` renders component `Rooms/Live` with expected props.

**Interfaces — Consumes:** `POST /rooms/{room}/join`, chat/hand endpoints & `room.{id}` channel events from Task 14, mute endpoint from Task 13.
**Produces (`useLiveRoom(roomId)`):** reactive `participants: {identity, name, role: 'teacher'|'student'|'principal', observer, cameraTrack, screenTrack, micMuted, isSpeaking}[]`, `localState: {micMuted, cameraOn, deafened, sharing}`, actions `connect()`, `toggleMic()`, `toggleCamera()`, `toggleDeafen()` (deafen = mute all remote audio elements **and** mute own mic; undeafen restores prior mic state), `toggleShare()` (teachers only), `leave()`.

Layout (approved mockup "B v2"): dark theme; header with room name + "N min left" from `closes_at`; stage = teacher tiles (2-col), green ring on `isSpeaking`; when any teacher shares, screen takes the stage and teachers move into the tile row; grid = 5 columns of student tiles (camera or name, icons 🔇 / 🎧 / ✋); "Principal observing" badge when an observer is present; right chat panel (raised hands list on top with "lower" buttons for teachers; messages; input; teachers see delete per message, mute per student tile); bottom bar: Mute, Deafen, Camera, Share screen (hidden for students), Raise hand (students), Leave. On `RoomEvent.Disconnected` with reason participant removed → redirect to `/rooms` with flash "Class time has ended." Join errors: `full` → "Room full", `locked` → "This room isn't open yet."

- [ ] **Step 1:** Write Pest smoke test (`assertInertia(fn($p)=>$p->component('Rooms/Live')->where('room.is_teacher', true))`) → FAIL.
- [ ] **Step 2:** Implement composable, components, page.
- [ ] **Step 3:** `php artisan test` PASS; `npm run build` PASS; type check PASS.
- [ ] **Step 4:** Commit `feat: live room UI with stage, grid, chat and controls`.
- [ ] **Phase 4 boundary → phase-batch review.**

# Phase 5 — Attendance

### Task 16: Attendance report service

**Files:** `app/Services/AttendanceReport.php`; Test `tests/Unit/AttendanceReportTest.php`.

**Interfaces — Produces:** `AttendanceReport::rows(User $viewer, AttendanceFilters $f): Collection<AttendanceRow>`.
- `final readonly class AttendanceFilters { CarbonImmutable $from; CarbonImmutable $to; ?int $roomId; ?int $teacherId; ?Role $role; }` with `static fromRequest(Request)` (defaults: from = start of current month, to = today).
- `final readonly class AttendanceRow { int $userId; string $name; ?string $studentId; Role $role; int $roomId; string $roomName; string $date; ?string $firstJoined; ?string $lastLeft; int $minutesPresent; ?int $minutesScheduled; }` + `toArray()`.
- Algorithm: for each room visible to viewer (filter room/teacher) and each occurrence in range (`RoomSchedule::occurrencesBetween`, only dates ≤ today): for each rostered student with `added_on <= date` → one row; minutes = union of that day's presence intervals clipped to `[start,end]` (merge overlaps), floor to whole minutes, `minutesScheduled` = window length. For teachers: one row per day they have presences in that room, unclipped, `minutesScheduled` = window length if occurrence else null. Restrict to `Hierarchy::visibleUserIds($viewer)`; filter by role. Exclude principal observer presences. Sort by date desc, room, name.

- [ ] **Step 1: Failing tests:** student never joined → row with 0 / 60; joined 07:50–08:20 and 08:15–08:40 → 40 (clip + overlap merge); joined 08:00–09:30 → 60; cancelled day → no row; student added Nov 6 → no rows for Nov 2/4; T1 viewer never sees S2 rows; head teacher sees T1's own teacher rows; role filter `teacher` returns only teacher rows.
- [ ] **Steps 2–4**, **Step 5:** Commit `feat: attendance minutes report`.

### Task 17: Attendance page + Excel export + login history

**Files:** `composer require maatwebsite/excel`; `app/Http/Controllers/AttendanceController.php`; `app/Exports/AttendanceExport.php`, `LoginHistoryExport.php`; `resources/js/pages/Attendance/Index.vue`; routes `role:principal,head_teacher,teacher`; Test `tests/Feature/AttendanceTest.php`.

**Interfaces — Produces:** `GET /attendance?from&to&room_id&teacher_id&role&tab=rooms|logins` → props `rows` (paginated 50 for display), `filters`, filter options (rooms/teachers visible to viewer; role options: principal sees all roles, HT sees teacher/student, teacher sees student only). `GET /attendance/export?...same` → `.xlsx` named `attendance-{from}-{to}.xlsx` with columns: Name, ID Number, Role, Room, Date, First joined, Last left, Minutes present, Minutes scheduled, Present/Scheduled (e.g. "52 / 60"). Logins tab: `site_sessions` for visible users (Name, ID/Email, Role, Logged in, Logged out, Ended by, Minutes); `GET /attendance/logins/export` → `login-history-{from}-{to}.xlsx`.

- [ ] **Step 1: Failing tests:** student GET `/attendance` → 403; T1 rows exclude S2; `Excel::fake()` export → `Excel::assertDownloaded('attendance-2026-11-01-2026-11-30.xlsx', fn($e)=> $e->collection()->count() === <expected>)`; HT role filter `principal` ignored/rejected (422); logins tab shows only visible users.
- [ ] **Steps 2–4**, **Step 5:** Commit `feat: attendance page with Excel export`.

### Task 18: Setup & deploy README

**Files:** `README.md`.
- [ ] **Step 1:** Document: local setup (`composer install`, `npm install`, `cp .env.example .env`, `php artisan key:generate`, `migrate`, `school:make-principal`), LiveKit Cloud project + keys + webhook URL `https://<domain>/livekit/webhook`, Reverb (`php artisan reverb:start`), queue worker, scheduler (`* * * * * php artisan schedule:run`), MySQL `.env` values, HTTPS requirement for camera/mic, and a `php artisan db:seed --class=DemoSeeder` demo (create `database/seeders/DemoSeeder.php`: 1 principal, 1 HT, 2 teachers, 12 students, 2 rooms open now — passwords `password`).
- [ ] **Step 2:** `php artisan migrate:fresh --seed --seeder=DemoSeeder` succeeds; `php artisan test` all PASS.
- [ ] **Step 3:** Commit `docs: setup, deploy and demo seeder`.
- [ ] **Phase 5 boundary → phase-batch review.**
