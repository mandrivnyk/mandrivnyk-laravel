<?php

namespace App\Modules\Suppliers\Journal;

use App\Models\User;
use App\Modules\Suppliers\Models\StockSyncSupplier;
use App\Modules\Suppliers\Models\StockSyncSupplierEvent;
use App\Modules\Suppliers\Profile\SupplierProfileForm;

/**
 * P-523: writes the journal of supplier credentials. The screen of a profile lives under Power::Setup (the owner's
 * decision, P-523) and the line is read where only full access goes. A line is about a FACT: who, when, which profile
 * (by code), which fields (by name). Nothing here receives a value of a credential, so nothing can leak: the callers
 * pass booleans and the record's own diff, and the sentence is built from the NAMES below.
 */
final class StockSyncSupplierJournal
{
    /** The fields of credentials, in the order the owner's card names them. */
    public const FIELDS = [
        'login' => 'логін',
        'password' => 'пароль',
        'url' => 'адреса входу',
        'extra' => 'додаткові параметри',
    ];

    /**
     * @param  list<string>  $fields  keys of {@see FIELDS}
     */
    public static function replaced(?User $actor, string $profileCode, array $fields): void
    {
        $names = [];
        foreach (self::FIELDS as $key => $name) {
            if (in_array($key, $fields, true)) {
                $names[] = $name;
            }
        }
        if ($names === []) {
            return;
        }

        self::write($actor, StockSyncSupplierEvent::REPLACED, $profileCode, "Доступи профілю «{$profileCode}» замінено: ".implode(', ', $names));
    }

    public static function erased(?User $actor, string $profileCode): void
    {
        self::write($actor, StockSyncSupplierEvent::ERASED, $profileCode, "Доступи профілю «{$profileCode}» стерто");
    }

    /**
     * P-535: the profile is gone. Like {@see replaced()}, it cannot be handed a value: only keys of {@see FIELDS},
     * which {@see held()} derives from the record and returns as names alone.
     *
     * @param  list<string>  $held  keys of {@see FIELDS} that the profile still held
     */
    public static function deleted(?User $actor, string $profileCode, array $held): void
    {
        $names = [];
        foreach (self::FIELDS as $key => $name) {
            if (in_array($key, $held, true)) {
                $names[] = $name;
            }
        }
        $tail = $names === [] ? 'доступів у ньому не було' : 'у ньому були: '.implode(', ', $names);

        self::write($actor, StockSyncSupplierEvent::DELETED, $profileCode, "Профіль «{$profileCode}» видалено; {$tail}");
    }

    /**
     * Which credential fields a profile holds. Only the answer (keys) leaves this method, never the values tested.
     *
     * @return list<string>
     */
    public static function held(StockSyncSupplier $record): array
    {
        $held = [];
        if ((string) $record->auth_login !== '') {
            $held[] = 'login';
        }
        if ($record->auth_password !== null && (string) $record->auth_password !== '') {
            $held[] = 'password';
        }
        if ((string) $record->auth_url !== '') {
            $held[] = 'url';
        }
        // The stored value, not sanitizeAuthExtra(): that one fills in defaults ('login', 'password') nobody typed.
        $stored = is_array($record->auth_extra) ? $record->auth_extra : [];
        if (array_filter(array_intersect_key($stored, array_flip(SupplierProfileForm::VISIBLE_EXTRA)), fn ($v) => trim((string) $v) !== '') !== []) {
            $held[] = 'extra';
        }

        return $held;
    }

    /**
     * Which fields a save touched. Compares the record after the save with what it was before; only the answer
     * (names) leaves this method, never the values compared.
     *
     * @param  array<string, mixed>  $before  `auth_login`, `auth_url`, `auth_extra` as they were
     * @return list<string>
     */
    public static function touched(StockSyncSupplier $record, array $before, bool $passwordChanged): array
    {
        $fields = [];
        if ((string) ($before['auth_login'] ?? '') !== (string) $record->auth_login) {
            $fields[] = 'login';
        }
        if ($passwordChanged) {
            $fields[] = 'password';
        }
        if ((string) ($before['auth_url'] ?? '') !== (string) $record->auth_url) {
            $fields[] = 'url';
        }
        $was = SupplierProfileForm::sanitizeAuthExtra($before['auth_extra'] ?? null);
        $now = SupplierProfileForm::sanitizeAuthExtra($record->auth_extra);
        $visible = array_flip(SupplierProfileForm::VISIBLE_EXTRA);
        if (array_intersect_key($was, $visible) != array_intersect_key($now, $visible)) {
            $fields[] = 'extra';
        }

        return $fields;
    }

    private static function write(?User $actor, string $type, string $code, string $note): void
    {
        StockSyncSupplierEvent::create([
            'actor_id' => $actor?->id,
            'profile_code' => $code,
            'type' => $type,
            'occurred_at' => now(),
            'note' => $note,
        ]);
    }
}
