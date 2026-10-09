<?php

namespace App\Modules\Rental\Models;

use App\Modules\Rental\Enums\BoardMarkKind;
use App\Modules\Rental\Exceptions\BoardMarksAreFixed;
use App\Modules\Rental\Fleet\BoardMarks;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * P-178: the letter and the legend words of one {@see BoardMarkKind}. `code` is not fillable and
 * cannot change; a row exists only for a kind the enum has, and is never deleted. The board reads
 * these through {@see BoardMarks}, nothing else does.
 */
#[Fillable(['mark', 'name_uk', 'name_ru'])]
class BoardMark extends Model
{
    /** The widest mark, in characters: the unit column is 3.25rem (P-140) and "УБ" is already two. */
    public const MAX_LENGTH = 3;

    protected $table = 'board_marks';

    protected static function booted(): void
    {
        static::creating(function (self $mark): void {
            if (BoardMarkKind::tryFrom((string) $mark->getAttribute('code')) === null) {
                throw BoardMarksAreFixed::make();
            }
        });

        static::updating(function (self $mark): void {
            if ($mark->isDirty('code')) {
                throw BoardMarksAreFixed::make();
            }
        });

        static::deleting(function (): void {
            throw BoardMarksAreFixed::make();
        });

        static::saved(fn () => app(BoardMarks::class)->forget());
    }
}
