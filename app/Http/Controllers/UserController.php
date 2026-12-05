<?php

namespace App\Http\Controllers;

use App\Models\Menu;
use App\Models\User;
use App\Models\UserHasMenu;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class UserController extends Controller
{
    public function index(): View
    {
        $users = User::where('role', '!=', 'admin')->where('deleted_at', null)->paginate(10);

        $title = 'User';
        return view('user.index', compact('title', 'users'));
    }

    public function store(Request $request): \Illuminate\Http\RedirectResponse
    {
        $validator = Validator::make($request->all(), [
            'username' => ['required', 'string', 'max:255', Rule::unique('users')->whereNull('deleted_at')],
            'email'    => ['required', 'email', 'max:255', Rule::unique('users')->whereNull('deleted_at')],
            'name'     => 'required|string|max:255',
            'password' => 'required|string|min:6',
            'role'     => 'required|in:inbound,outbound,mobile,inventory',
        ]);

        if ($validator->fails()) {
            $msg = $validator->errors()->first();

            // Name the active user that owns the conflicting username/email so it's actionable.
            $active = User::whereNull('deleted_at')
                ->where(function ($q) use ($request) {
                    $q->where('username', $request->post('username'))
                      ->orWhere('email', $request->post('email'));
                })
                ->first();

            if ($active) {
                $msg .= " (dipakai user aktif: {$active->username} / {$active->email}, role {$active->role})";
            }

            return back()->with('error', $msg);
        }

        try {
            // Reuse the soft-deleted account holding this username: its id keeps menu access and audit links intact.
            $revive = User::whereNotNull('deleted_at')
                ->where('username', $request->post('username'))
                ->first();

            // Another deleted account may still hold the requested email; park it so the unique index frees up.
            User::whereNotNull('deleted_at')
                ->where('email', $request->post('email'))
                ->when($revive, fn ($q) => $q->where('id', '!=', $revive->getKey()))
                ->get()
                ->each(fn (User $u) => $u->update(['email' => $u->email . '#deleted-' . $u->id]));

            $data = [
                'username'  => $request->post('username'),
                'name'      => $request->post('name'),
                'email'     => $request->post('email'),
                'password'  => Hash::make($request->post('password')),
                'role'      => $request->post('role'),
                'deleted_at' => null,
            ];

            $revive ? $revive->update($data) : User::create($data);

            return back()->with('success', 'User created successfully');
        } catch (\Exception $err) {
            Log::error($err->getMessage());
            Log::error($err->getTraceAsString());
            return back()->with('error', 'Create user failed: ' . $err->getMessage());
        }
    }

    public function delete(Request $request): \Illuminate\Http\JsonResponse
    {
        User::where('id', $request->get('id'))
            ->update([
                'deleted_at' => now(),
            ]);

        return response()->json([
            'success' => true,
        ]);
    }

    public function find(Request $request): \Illuminate\Http\JsonResponse
    {
        $user = User::find($request->get('id'));

        return response()->json([
            'success'   => true,
            'data'      => $user,
        ]);
    }

    public function update(Request $request): \Illuminate\Http\JsonResponse
    {
        User::where('id', $request->post('id'))
            ->update([
                'username'  => $request->post('username'),
                'name'      => $request->post('name'),
                'email'     => $request->post('email'),
            ]);

        if ($request->post('password') != "********") {
            User::where('id', $request->post('id'))
                ->update([
                    'password' => Hash::make($request->post('password')),
                ]);
        }

        return response()->json([
            'success'   => true,
        ]);
    }

    public function menu(Request $request): View
    {
        $user = User::find($request->query('id'));

        $userHasMenu = Menu::with(['userHasMenu' => function ($query) use ($user) {
            $query->where('user_id', $user->id);
        }])->get();

        $title = 'User';
        return view('user.menu', compact('title', 'userHasMenu', 'user'));
    }

    public function menuStore(Request $request): \Illuminate\Http\JsonResponse
    {
        if ($request->post('type') == 'disable') {
            UserHasMenu::where('menu_id', $request->post('menuId'))
                ->where('user_id', $request->post('userId'))
                ->delete();
        } else {
            UserHasMenu::create([
                'user_id' => $request->post('userId'),
                'menu_id' => $request->post('menuId'),
            ]);
        }

        return response()->json([
            'success' => true,
        ]);
    }
}
