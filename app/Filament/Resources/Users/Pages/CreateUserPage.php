<?php

namespace App\Filament\Resources\Users\Pages;

use App\Access\AccessRefused;
use App\Access\Actions\AssignRole;
use App\Access\Actions\CreateUser;
use App\Access\StartingPassword;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\CreateRecord;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Making a user and giving them a role are two steps (CreateUser, then AssignRole): a user without a
 * role does not enter the panel (P-249). The owner writes the starting password himself (P-259).
 */
class CreateUserPage extends CreateRecord
{
    protected static string $resource = UserResource::class;

    public function getTitle(): string|Htmlable
    {
        return __('Новий користувач');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label(fn () => __('Імʼя'))->required()->maxLength(255),
            TextInput::make('email')->label('Email')->email()->required()->maxLength(255)
                ->unique(User::class, 'email'),
            Select::make('role')->label(fn () => __('Роль'))->options(fn () => UserResource::roleOptions())
                ->placeholder(__('Без ролі'))
                ->helperText(__('Без ролі людина до панелі не ввійде. Роль можна дати й пізніше.')),
            TextInput::make('password')->label(fn () => __('Початковий пароль'))->password()->required()->rule(new StartingPassword)
                ->autocomplete('new-password')
                ->helperText(__('Пароль вписуєте ви — для цієї людини, а не вона собі. Змінити його самій їй поки ніде, тож доки немає екрана зміни пароля, його знаєте ви. Щонайменше :min символів; вимог до складу немає.', ['min' => StartingPassword::MIN_CHARACTERS])),
        ]);
    }

    /**
     * Whatever came of the attempt, the password is not kept in the page state: otherwise it would
     * travel back to the browser in the snapshot of a failed attempt.
     */
    public function create(bool $another = false): void
    {
        try {
            parent::create($another);
        } finally {
            $this->data['password'] = null;
        }
    }

    /** The rules are the actions'; the actor is the real user, never null (null is the server shell). */
    protected function handleRecordCreation(#[\SensitiveParameter] array $data): Model
    {
        try {
            $user = (new CreateUser)(auth()->user(), $data['name'], $data['email'], $data['password']);
            if (filled($data['role'] ?? null)) {
                (new AssignRole)(auth()->user(), $user, $data['role']);
            }

            return $user;
        } catch (AccessRefused|AuthorizationException|InvalidArgumentException $e) {
            UserResource::refusal($e);
            $this->halt();
        }
    }
}
