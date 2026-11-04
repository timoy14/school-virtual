<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StaffRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class StaffController extends Controller
{
    public function index(Request $request): Response
    {
        $staff = User::query()
            ->whereIn('role', [Role::Teacher->value, Role::HeadTeacher->value])
            ->with('headTeacher:id,first_name,last_name')
            ->orderBy('last_name')->orderBy('first_name')
            ->get()
            ->map(fn (User $u) => [
                'id' => $u->id,
                'first_name' => $u->first_name,
                'last_name' => $u->last_name,
                'full_name' => $u->full_name,
                'email' => $u->email,
                'role' => $u->role->value,
                'status' => $u->status->value,
                'head_teacher_id' => $u->head_teacher_id,
                'head_teacher_name' => $u->headTeacher?->full_name,
            ]);

        return Inertia::render('Admin/Staff/Index', [
            'status' => $request->session()->get('status'),
            'staff' => $staff,
            'headTeachers' => $staff->where('role', Role::HeadTeacher->value)
                ->where('status', UserStatus::Active->value)
                ->map(fn ($u) => ['id' => $u['id'], 'full_name' => $u['full_name']])
                ->values(),
        ]);
    }

    public function store(StaffRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $role = Role::from($data['role']);

        $user = new User;
        $user->first_name = $data['first_name'];
        $user->last_name = $data['last_name'];
        $user->email = $data['email'];
        $user->password = $data['password'];
        $user->role = $role;
        $user->status = UserStatus::Active;
        $user->head_teacher_id = $role === Role::Teacher ? ($data['head_teacher_id'] ?? null) : null;
        $user->save();

        return back()->with('status', 'Staff member created.');
    }

    public function update(StaffRequest $request, User $user): RedirectResponse
    {
        $this->ensureManageable($user);
        $data = $request->validated();
        $role = Role::from($data['role']);

        $user->first_name = $data['first_name'];
        $user->last_name = $data['last_name'];
        $user->email = $data['email'];
        if (! empty($data['password'])) {
            $user->password = $data['password'];
        }
        $user->role = $role;
        $user->head_teacher_id = $role === Role::Teacher ? ($data['head_teacher_id'] ?? null) : null;
        $user->save();

        if ($role !== Role::HeadTeacher) {
            // Demoted (or still a teacher): nobody may report to a non head teacher.
            User::where('head_teacher_id', $user->id)->update(['head_teacher_id' => null]);
        }

        return back()->with('status', 'Staff member updated.');
    }

    public function deactivate(User $user): RedirectResponse
    {
        $this->ensureManageable($user);
        $user->forceFill(['status' => UserStatus::Deactivated])->save();

        return back()->with('status', 'Staff member deactivated.');
    }

    public function activate(User $user): RedirectResponse
    {
        $this->ensureManageable($user);
        $user->forceFill(['status' => UserStatus::Active])->save();

        return back()->with('status', 'Staff member activated.');
    }

    private function ensureManageable(User $user): void
    {
        abort_unless($user->role === Role::Teacher || $user->role === Role::HeadTeacher, 404);
    }
}
