<?php

namespace App\Access\Actions;

use App\Access\StartingPassword;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;

/**
 * P-259 / ADR 0031 (Поправка 2026-10-12): the owner lets a person in. Until this action nothing in
 * the code could make a user row at all.
 *
 * Creating and giving a role are TWO steps on purpose: the user made here has NO role, so the panel
 * does not let them in (P-249) until {@see AssignRole} is called. This action cannot hand out access
 * as a side effect.
 *
 * First entry, the owner's word of 2026-10-12: the owner writes the starting password himself.
 * It is hashed here and the plain text is not kept: it is not stored, not returned and not logged
 * (#[\SensitiveParameter] keeps it out of a stack trace; PHP would print its first characters).
 */
final class CreateUser
{
    public function __invoke(?User $actor, string $name, string $email, #[\SensitiveParameter] string $password): User
    {
        AccessGuard::onlyFullAccess($actor);

        if (($words = StartingPassword::refusal($password)) !== null) {
            throw new InvalidArgumentException($words);
        }

        $user = new User(['name' => $name, 'email' => $email, 'password' => Hash::make($password)]);
        $user->save();

        return $user;
    }
}
