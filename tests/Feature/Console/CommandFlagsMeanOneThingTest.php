<?php

namespace Tests\Feature\Console;

use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Tests\TestCase;

/**
 * P-515: one word, one meaning, across the whole tree. `--force` was found carrying BOTH meanings in two
 * commands of one module - «overwrite what is already there» in `suppliers:presets:import` and «do not ask»
 * in `suppliers:sync:apply` - and the owner's decision was to retire the word rather than reassign it,
 * because people type `--force` WITHOUT reading the help. A disagreement in it therefore costs more than a
 * disagreement in any other word: the reader who learned it on one command gets other behaviour on the
 * next, with nothing on screen to say so.
 *
 * These are guards, not a description: the divergence comes back RED, instead of coming back quietly.
 */
class CommandFlagsMeanOneThingTest extends TestCase
{
    private const RETIRED = '{--force';

    /**
     * The card's own «Готово, коли», as a test: `grep -rn "{--force" app/` finds nothing. A command that
     * declares it again is caught here, and not by whoever types it a month later.
     */
    public function test_no_command_declares_the_retired_word_any_more(): void
    {
        $guilty = [];
        foreach ($this->phpFilesUnder(app_path()) as $path) {
            if (str_contains((string) file_get_contents($path), self::RETIRED)) {
                $guilty[] = str_replace(base_path().'/', '', $path);
            }
        }

        $this->assertSame([], $guilty, '--force is out of use (P-515): say --yes for «do not ask» and --overwrite for «replace what is there»');
    }

    /**
     * The two commands of the card say it in the SAME words, not merely with the same meaning: the help of
     * one is then worth reading for the other, which is the whole point the owner's check names.
     */
    public function test_the_two_commands_of_the_card_describe_yes_identically(): void
    {
        $commands = Artisan::all();
        $this->assertArrayHasKey('suppliers:presets:import', $commands);
        $this->assertArrayHasKey('suppliers:sync:apply', $commands);

        $import = $commands['suppliers:presets:import']->getDefinition();
        $apply = $commands['suppliers:sync:apply']->getDefinition();

        $this->assertTrue($import->hasOption('yes'));
        $this->assertTrue($apply->hasOption('yes'));
        $this->assertSame(
            $import->getOption('yes')->getDescription(),
            $apply->getOption('yes')->getDescription(),
            'the same flag in two commands of one module must read the same',
        );

        $this->assertTrue($import->hasOption('overwrite'), 'the «replace what is there» meaning has its own word now');
        $this->assertFalse($apply->hasOption('overwrite'), 'the apply command never had that meaning');
    }

    /**
     * Tree-wide, and looser on purpose: a `--yes` anywhere means «do not ask». `runs:leftovers` says it
     * about its own `--drop`, which is the same meaning in more detail, so the guard asks for the meaning
     * and not for the wording - the exact wording is asked of the card's two commands above.
     */
    public function test_every_yes_in_the_tree_means_do_not_ask(): void
    {
        $found = [];
        foreach (Artisan::all() as $name => $command) {
            $definition = $command->getDefinition();
            if (! $definition->hasOption('yes')) {
                continue;
            }
            $found[$name] = $definition->getOption('yes')->getDescription();
        }

        $this->assertNotSame([], $found, 'the flag exists somewhere, or this guard guards nothing');
        foreach ($found as $name => $description) {
            $this->assertStringContainsStringIgnoringCase('do not ask', $description, $name.': --yes means «do not ask»');
        }
    }

    /**
     * And the retired word must be REFUSED, not ignored. Silent ignoring would be the worst outcome of this
     * card: the person types what they remember, sees no error, and gets the default behaviour of a command
     * they meant to force. Symfony refuses an unknown option by itself - this states it, so a later
     * «compatibility» alias cannot bring the trap back unnoticed.
     */
    public function test_the_retired_word_is_refused_and_not_ignored(): void
    {
        $this->expectException(InvalidOptionException::class);

        $this->artisan('suppliers:sync:apply', ['supplier' => 'terra', '--force' => true])->run();
    }

    public function test_the_retired_word_is_refused_by_the_import_too(): void
    {
        $this->expectException(InvalidOptionException::class);

        $this->artisan('suppliers:presets:import', ['--force' => true])->run();
    }

    /** @return list<string> */
    private function phpFilesUnder(string $directory): array
    {
        $files = [];
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }
}
