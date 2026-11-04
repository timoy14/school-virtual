<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StudentRequest;
use App\Models\User;
use App\Services\Hierarchy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class StudentController extends Controller
{
    public function __construct(private Hierarchy $hierarchy) {}

    public function index(Request $request): Response
    {
        $viewer = $request->user();
        $students = User::query()
            ->role(Role::Student)
            ->whereIn('id', $this->hierarchy->manageableStudentIds($viewer))
            ->with('teachers:id,first_name,last_name')
            ->orderBy('last_name')->orderBy('first_name')
            ->get()
            ->map(fn (User $u) => [
                'id' => $u->id,
                'first_name' => $u->first_name,
                'last_name' => $u->last_name,
                'full_name' => $u->full_name,
                'student_id' => $u->student_id,
                'status' => $u->status->value,
                'teacher_ids' => $u->teachers->pluck('id')->values(),
                'teacher_names' => $u->teachers->map(fn ($t) => $t->full_name)->values(),
            ]);

        $teachers = User::query()
            ->whereIn('id', $this->hierarchy->assignableTeacherIds($viewer))
            ->where('status', UserStatus::Active->value)
            ->orderBy('last_name')->orderBy('first_name')
            ->get()
            ->map(fn (User $u) => ['id' => $u->id, 'full_name' => $u->full_name]);

        return Inertia::render('Admin/Students/Index', [
            'status' => $request->session()->get('status'),
            'tab' => $request->query('status') === 'pending' ? 'pending' : 'all',
            'students' => $students,
            'teachers' => $teachers,
            'canChangeTeachers' => $viewer->isPrincipal() || $viewer->isHeadTeacher(),
        ]);
    }

    public function store(StudentRequest $request): RedirectResponse
    {
        $data = $request->validated();

        DB::transaction(function () use ($data) {
            $user = new User;
            $user->first_name = $data['first_name'];
            $user->last_name = $data['last_name'];
            $user->student_id = $data['student_id'];
            $user->email = null;
            $user->password = $data['password'];
            $user->role = Role::Student;
            $user->status = UserStatus::Active;
            $user->save();
            $user->teachers()->sync($data['teacher_ids']);
        });

        return back()->with('status', 'Student created.');
    }

    public function update(StudentRequest $request, User $student): RedirectResponse
    {
        $data = $request->validated();

        DB::transaction(function () use ($request, $student, $data) {
            $student->first_name = $data['first_name'];
            $student->last_name = $data['last_name'];
            if (isset($data['student_id'])) {
                $student->student_id = $data['student_id'];
            }
            if (! empty($data['password'])) {
                $student->password = $data['password'];
            }
            $student->save();

            if (isset($data['teacher_ids'])) {
                $this->syncWithinScope($request->user(), $student, $data['teacher_ids']);
            }
        });

        return back()->with('status', 'Student updated.');
    }

    public function approve(Request $request, User $student): RedirectResponse
    {
        $this->authorizeStudent($request, $student);
        abort_unless($student->status === UserStatus::Pending, 409, 'Student is not pending.');

        $viewer = $request->user();
        $data = $request->validate([
            'teacher_ids' => ['sometimes', 'array', 'min:1'],
            'teacher_ids.*' => [
                'integer',
                Rule::in($this->hierarchy->assignableTeacherIds($viewer)->all()),
                Rule::exists('users', 'id')
                    ->whereIn('role', [Role::Teacher->value, Role::HeadTeacher->value])
                    ->where('status', UserStatus::Active->value),
            ],
        ]);
        abort_if(isset($data['teacher_ids']) && ! ($viewer->isPrincipal() || $viewer->isHeadTeacher()), 403);

        DB::transaction(function () use ($viewer, $student, $data) {
            $student->forceFill(['status' => UserStatus::Active])->save();
            if (isset($data['teacher_ids'])) {
                $this->syncWithinScope($viewer, $student, $data['teacher_ids']);
            }
        });

        return back()->with('status', 'Student approved.');
    }

    public function resetPassword(Request $request, User $student): RedirectResponse
    {
        $this->authorizeStudent($request, $student);
        $data = $request->validate(['password' => ['required', 'string', Password::defaults()]]);

        $student->password = $data['password'];
        $student->save();

        return back()->with('status', 'Password reset.');
    }

    public function deactivate(Request $request, User $student): RedirectResponse
    {
        $this->authorizeStudent($request, $student);
        $student->forceFill(['status' => UserStatus::Deactivated])->save();

        return back()->with('status', 'Student deactivated.');
    }

    public function activate(Request $request, User $student): RedirectResponse
    {
        $this->authorizeStudent($request, $student);
        $student->forceFill(['status' => UserStatus::Active])->save();

        return back()->with('status', 'Student activated.');
    }

    private function authorizeStudent(Request $request, User $student): void
    {
        abort_unless($student->isStudent(), 404);
        abort_unless($this->hierarchy->canManageStudent($request->user(), $student), 403);
    }

    /**
     * Replace the viewer's in-scope teacher links, keeping links to teachers
     * outside the viewer's scope (e.g. another head teacher's team).
     *
     * @param  array<int, int>  $teacherIds
     */
    private function syncWithinScope(User $viewer, User $student, array $teacherIds): void
    {
        $scope = $this->hierarchy->assignableTeacherIds($viewer);
        $kept = $student->teachers()->pluck('users.id')->reject(fn ($id) => $scope->contains($id));
        $student->teachers()->sync($kept->merge($teacherIds)->unique()->values()->all());
    }
}
