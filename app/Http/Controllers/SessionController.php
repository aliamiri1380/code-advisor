<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final class SessionController
{
    public function show(Request $request): JsonResponse
    {
        return response()->json(['user' => $request->user(), 'csrf' => $request->session()->token()]);
    }

    public function register(Request $request): JsonResponse
    {
        $request->merge(['email' => strtolower($request->string('email')->toString())]);
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'email' => 'required|email|max:255|unique:users,email',
            'password' => 'required|string|min:12|max:72',
        ]);
        if (strlen($data['password']) > 72) {
            throw ValidationException::withMessages(['password' => 'Use a password of no more than 72 bytes.']);
        }
        Auth::login(User::query()->create($data));
        $request->session()->regenerate();

        return $this->show($request)->setStatusCode(201);
    }

    public function login(Request $request): JsonResponse
    {
        $request->merge(['email' => strtolower($request->string('email')->toString())]);
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|string|max:72']);
        if (! Auth::attempt($data)) {
            throw ValidationException::withMessages(['email' => 'Those credentials did not match.']);
        }
        $request->session()->regenerate();

        return $this->show($request);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return $this->show($request);
    }
}
