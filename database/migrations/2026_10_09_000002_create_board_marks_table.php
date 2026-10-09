<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * docs/tasks/P-178-board-marks-are-editable.md: the four short marks of the occupancy board and
 * their legend words are data the owner edits, the codes are not. A closed set of four rows
 * (start, end, verbal, pinned), seeded here and never added to or removed through the admin.
 *
 * The letters and words below are written out, not read from any class (P-98): they are the ones
 * the board showed before this migration, so the board reads the same after it. `mark` is at most
 * 3 characters: the unit column is 3.25rem wide (P-140), and "УБ" is already two.
 *
 * These are the marks the board DRAWS. The codes the sheet reader RECOGNISES in the owner's .xlsx
 * (`SheetBookingStripsReader::CODES`) are another thing and do not read this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('board_marks', function (Blueprint $table) {
            $table->id();
            $table->string('code', 16)->unique();
            $table->string('mark', 3)->unique();
            $table->string('name_uk');
            $table->string('name_ru')->nullable();
            $table->timestamps();
        });

        $now = now();
        $rows = [
            ['start', 'З', 'видано (перший день броні)', 'выдано (первый день брони)'],
            ['end', 'С', 'здано (останній день броні)', 'сдано (последний день брони)'],
            ['verbal', 'УБ', 'усна бронь', 'устная бронь'],
            ['pinned', 'П', 'річ закріплено за бронню, але ще не видано (пунктирна рамка)', 'вещь закреплена за бронью, но ещё не выдана (пунктирная рамка)'],
        ];

        foreach ($rows as [$code, $mark, $uk, $ru]) {
            DB::table('board_marks')->insert([
                'code' => $code, 'mark' => $mark, 'name_uk' => $uk, 'name_ru' => $ru,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('board_marks');
    }
};
