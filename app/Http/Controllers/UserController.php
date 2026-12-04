<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('viewAny', User::class);
        $q = User::query();
        if ($s = trim((string) $request->query('search'))) {
            $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('email', 'like', "%{$s}%"));
        }
        if (in_array($r = $request->query('role'), ['admin', 'member'], true)) {
            $q->where('role', $r);
        }
        if (in_array($a = $request->query('active'), ['1', '0'], true)) {
            $q->where('is_active', $a === '1');
        }

        return view('users.index', ['users' => $q->withCount('clients')->orderBy('name')->paginate(15)->withQueryString()]);
    }

    public function create()
    {
        $this->authorize('create', User::class);

        return view('users.form', ['user' => new User(['role' => 'member'])]);
    }

    public function store(Request $request, ActivityLogger $log): RedirectResponse
    {
        $this->authorize('create', User::class);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190', 'unique:users,email'],
            'role' => ['required', Rule::in([User::ROLE_ADMIN, User::ROLE_MEMBER])],
            'password' => ['required', 'confirmed', Password::min(12)->letters()->mixedCase()->numbers()],
        ]);
        $user = User::create(['name' => $data['name'], 'email' => strtolower($data['email']), 'role' => $data['role'], 'password' => $data['password'], 'is_active' => true]);
        $log->log('user.created', 'success', "User created: {$user->email}", ['role' => $user->role], null, $user);

        return redirect()->route('users.index')->with('status', 'User created. Share the password with them securely and ask them to keep it private.');
    }

    public function edit(User $user)
    {
        $this->authorize('update', $user);

        return view('users.form', ['user' => $user]);
    }

    public function update(Request $request, User $user, ActivityLogger $log): RedirectResponse
    {
        $this->authorize('update', $user);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190', Rule::unique('users', 'email')->ignore($user->id)],
            'role' => ['required', Rule::in([User::ROLE_ADMIN, User::ROLE_MEMBER])],
            'password' => ['nullable', 'confirmed', Password::min(12)->letters()->mixedCase()->numbers()],
        ]);

        // Lock-out protection: the last active administrator cannot be demoted.
        if ($user->isAdmin() && $data['role'] !== User::ROLE_ADMIN && ! User::where('role', 'admin')->where('is_active', true)->whereKeyNot($user->id)->exists()) {
            return back()->withErrors(['role' => 'This is the only active administrator and cannot be demoted.'])->withInput();
        }

        $user->fill(['name' => $data['name'], 'email' => strtolower($data['email']), 'role' => $data['role']]);
        if (filled($data['password'] ?? null)) {
            $user->password = $data['password'];
        }
        $user->save();
        $log->log('user.updated', 'success', "User updated: {$user->email}", ['role' => $user->role, 'password_changed' => filled($data['password'] ?? null)], null, $user);

        return redirect()->route('users.index')->with('status', 'User updated.');
    }

    public function toggleActive(User $user, ActivityLogger $log): RedirectResponse
    {
        $this->authorize('toggleActive', $user);
        if ($user->is_active && $user->isAdmin() && ! User::where('role', 'admin')->where('is_active', true)->whereKeyNot($user->id)->exists()) {
            return back()->with('error', 'The only active administrator cannot be deactivated.');
        }
        $user->update(['is_active' => ! $user->is_active]);
        $log->log($user->is_active ? 'user.activated' : 'user.deactivated', 'success', ($user->is_active ? 'User activated: ' : 'User deactivated: ').$user->email, [], null, $user);

        return back()->with('status', $user->is_active ? 'User activated.' : 'User deactivated. Their sessions end on their next request.');
    }
}
