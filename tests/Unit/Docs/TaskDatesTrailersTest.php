<?php

namespace Tests\Unit\Docs;

use App\Support\Docs\TaskDates;
use PHPUnit\Framework\TestCase;

/**
 * docs/tasks/M-08-agent-trailers.md: the trailers column of the dates file. The
 * values are the executor's self-report, so "nothing written" must stay empty and
 * never become 0.
 */
class TaskDatesTrailersTest extends TestCase
{
    public function test_a_commit_without_trailers_parses_to_empty_not_zero(): void
    {
        $r = TaskDates::parseTrailers('abc1234|');

        $this->assertCount(1, $r);
        $this->assertSame('abc1234', $r[0]['hash']);
        $this->assertSame([], $r[0]['agents']);
        $this->assertNull($r[0]['duration']);
        $this->assertSame('', $r[0]['durationText']);
    }

    public function test_several_agent_lines_give_several_agents_in_order(): void
    {
        $r = TaskDates::parseTrailers('abc1234|22m11s|etl-builder (sonnet)|porter (sonnet)');

        $this->assertSame(['etl-builder (sonnet)', 'porter (sonnet)'], $r[0]['agents']);
        $this->assertSame(22 * 60 + 11, $r[0]['duration']);
    }

    public function test_garbage_in_duration_is_not_zero_and_does_not_break_parsing(): void
    {
        $r = TaskDates::parseTrailers('abc1234|невідомо|porter (opus);def5678|22m|x');

        $this->assertNull($r[0]['duration']);
        $this->assertSame('невідомо', $r[0]['durationText']);
        $this->assertSame(['porter (opus)'], $r[0]['agents']);
        $this->assertSame(1320, $r[1]['duration']);
    }

    public function test_duration_forms(): void
    {
        $f = fn (string $d) => TaskDates::parseTrailers("a|{$d}")[0]['duration'];

        $this->assertSame(3900, $f('1h5m'));
        $this->assertSame(45, $f('45s'));
        $this->assertSame(0, $f('0s'));
        $this->assertNull($f('5m1h'));
        $this->assertNull($f('22 minutes'));
        $this->assertNull($f('-5m'));
    }

    public function test_each_code_commit_keeps_its_own_entry_in_the_file(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'dates');
        file_put_contents($path, implode("\t", ['A-01', '2026-09-01', '2026-09-03', '3', '2', 'aaa1111,bbb2222', 'aaa1111|1h|porter (sonnet);bbb2222|'])."\n"
            .implode("\t", ['A-02', '2026-09-01', '', '1', '0', '', ''])."\n"
            .implode("\t", ['A-03', '2026-09-01', '', '1', '1', 'ccc3333'])."\n"
            .implode("\t", ['A-04', '2026-09-01', '', '1'])."\n");
        $rows = TaskDates::fromFile($path)->rows;
        unlink($path);

        $this->assertSame(3600, $rows['A-01']['work'][0]['duration']);
        $this->assertNull($rows['A-01']['work'][1]['duration']);
        $this->assertSame([], $rows['A-01']['work'][1]['agents']);
        $this->assertSame([], $rows['A-02']['work']);
        $this->assertNull($rows['A-03']['work']);
        $this->assertNull($rows['A-04']['work']);
        $this->assertSame('2026-09-03', $rows['A-01']['closed']->format('Y-m-d'));
    }
}
