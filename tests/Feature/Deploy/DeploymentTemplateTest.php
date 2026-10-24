<?php

namespace Tests\Feature\Deploy;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * P-437: the deployment template and its check live in the repository, so a secret must never
 * arrive with them. The template is a list of NAMES: whatever carries a secret stays empty (the
 * owner fills it on the server), and the check script must at least parse.
 */
class DeploymentTemplateTest extends TestCase
{
    /** @return array<string, string> */
    private function template(): array
    {
        $values = [];
        foreach (explode("\n", (string) file_get_contents(base_path('.env.production.example'))) as $line) {
            if (preg_match('/^([A-Z][A-Z0-9_]*)=(.*)$/', $line, $m)) {
                $values[$m[1]] = $m[2];
            }
        }

        return $values;
    }

    #[Test]
    public function nothing_that_looks_like_a_secret_has_a_value_in_the_template(): void
    {
        $values = $this->template();
        $this->assertNotEmpty($values);

        $named = ['APP_KEY', 'DB_PASSWORD', 'DB_ROOT_PASSWORD', 'MAIL_USERNAME', 'MAIL_PASSWORD', 'NOVA_POSHTA_API_KEY',
            'TELEGRAM_BOT_TOKEN', 'TELEGRAM_CHAT_ID'];
        foreach ($named as $name) {
            $this->assertArrayHasKey($name, $values, "{$name} must be listed so the owner sees it");
            $this->assertSame('', $values[$name], "{$name} must be empty in the template: the owner fills it on the server");
        }

        foreach ($values as $name => $value) {
            if (preg_match('/(KEY|PASSWORD|TOKEN|SECRET)$/', $name) === 1 && $value !== 'null') {
                $this->assertSame('', $value, "{$name} looks like a secret and must be empty");
            }
        }
    }

    #[Test]
    public function the_template_describes_production_and_not_the_dev_machine(): void
    {
        $values = $this->template();

        $this->assertSame('production', $values['APP_ENV']);
        $this->assertSame('false', $values['APP_DEBUG']);
        $this->assertSame('mariadb', $values['DB_HOST']);
        $this->assertSame('smtp', $values['MAIL_MAILER']);
        $this->assertSame('', $values['SITE_PROKAT_HOST'], 'the domain is the owner\'s, not a .test default');
    }

    #[Test]
    public function the_check_script_is_valid_bash_and_is_executable(): void
    {
        $script = base_path('tools/deploy-check.sh');
        $this->assertFileExists($script);
        $this->assertTrue(is_executable($script), 'tools/deploy-check.sh must be executable');

        $syntax = new Process(['bash', '-n', $script]);
        $syntax->run();
        $this->assertTrue($syntax->isSuccessful(), $syntax->getErrorOutput());
    }
}
