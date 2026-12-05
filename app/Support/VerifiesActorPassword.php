<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

final class VerifiesActorPassword
{
    public static function assert(User $actor, mixed $password): void
    {
        if (! is_string($password) || $password === '' || ! Hash::check($password, $actor->password)) {
            throw ValidationException::withMessages([
                'actor_password' => ['Your password is incorrect.'],
            ]);
        }
    }
}
