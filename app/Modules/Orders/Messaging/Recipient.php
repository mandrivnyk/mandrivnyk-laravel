<?php

namespace App\Modules\Orders\Messaging;

/** P-376: who is told. Not a channel: the same person may be reached by several, and a channel serves one or the other. */
enum Recipient: string
{
    case Customer = 'customer';
    case Manager = 'manager';

    /** For the journal of the order, which the manager reads. */
    public function word(): string
    {
        return match ($this) {
            self::Customer => 'покупцеві',
            self::Manager => 'менеджерові',
        };
    }
}
