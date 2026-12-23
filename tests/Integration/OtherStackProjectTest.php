<?php

declare(strict_types=1);

namespace Castor\Docker\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

final class OtherStackProjectTest extends TestCase
{
    private const PROJECT = __DIR__ . '/../fixtures/other-stack-project';

    private const WRITTEN = ['compose.yaml', 'compose.generated.yaml', 'compose.override.yaml', '.home', 'api', 'app'];

    private string $castor;

    protected function setUp(): void
    {
        $castor = getenv('CASTOR_BINARY') ?: new ExecutableFinder()->find('castor');

        if (!$castor) {
            static::markTestSkipped('No castor binary found: install castor or set CASTOR_BINARY.');
        }

        $this->castor = $castor;

        if (!is_dir(self::PROJECT . '/.castor/vendor')) {
            $install = new Process([$castor, 'composer', 'install'], self::PROJECT, timeout: 300);
            $install->run();

            if (!$install->isSuccessful()) {
                static::markTestSkipped('Could not install the fixture dependencies: ' . $install->getErrorOutput());
            }
        }

        foreach (['compose.yaml', 'compose.generated.yaml', 'compose.override.yaml'] as $file) {
            @unlink(self::PROJECT . '/' . $file);
        }

        foreach (['.home', 'api', 'app'] as $directory) {
            @rmdir(self::PROJECT . '/' . $directory);
        }
    }

    public function testNothingIsWrittenAndTheServiceTasksRemain(): void
    {
        $process = $this->castor(['postgres:client', '--help']);

        static::assertTrue($process->isSuccessful(), "castor postgres:client --help failed:\n" . $process->getOutput() . $process->getErrorOutput());
        $this->assertNothingWritten();
    }

    /**
     * Docker compose runs on the file the project names, which it would refuse
     * to start without.
     */
    public function testTheCommandsRunOnTheStackOfTheProject(): void
    {
        $process = $this->castor(['docker:ps']);

        static::assertTrue($process->isSuccessful(), "castor docker:ps failed:\n" . $process->getOutput() . $process->getErrorOutput());
        $this->assertNothingWritten();
    }

    public function testTheTasksManagingThePluginStackStop(): void
    {
        $process = $this->castor(['docker:service:install', 'redis']);

        static::assertFalse($process->isSuccessful());
        // The console wraps the message wherever it likes.
        static::assertStringContainsString('"generate_compose_files"isfalse', (string) preg_replace('/\s+/', '', $process->getOutput() . $process->getErrorOutput()));
        $this->assertNothingWritten();
    }

    /**
     * The docker of this test only fails "docker compose run", with a code
     * nothing else exits with.
     *
     * @param list<string> $arguments
     */
    #[DataProvider('provideExitCodes')]
    public function testTheTasksExitWithTheCodeOfTheCommand(array $arguments, int $expected): void
    {
        $bin = sys_get_temp_dir() . '/castor-docker-' . bin2hex(random_bytes(6));
        mkdir($bin);
        file_put_contents($bin . '/docker', <<<'SH'
            #!/bin/sh
            for argument in "$@"; do
                [ "$argument" = run ] && exit 42
            done
            exit 0
            SH);
        chmod($bin . '/docker', 0o755);

        try {
            $process = $this->castor($arguments, ['PATH' => $bin . ':' . getenv('PATH')]);
        } finally {
            unlink($bin . '/docker');
            rmdir($bin);
        }

        static::assertSame($expected, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
    }

    /**
     * @return iterable<string, array{list<string>, int}>
     */
    public static function provideExitCodes(): iterable
    {
        yield 'a console command' => [['app:symfony', 'unknown:command'], 42];
        yield 'a command given to bash' => [['app:bash', 'false'], 42];
        yield 'a shell' => [['app:bash'], 0];
    }

    private function assertNothingWritten(): void
    {
        foreach (self::WRITTEN as $path) {
            static::assertFileDoesNotExist(self::PROJECT . '/' . $path, \sprintf('"%s" must not be written when "generate_compose_files" is false.', $path));
        }
    }

    /**
     * @param list<string>          $arguments
     * @param array<string, string> $environment
     */
    private function castor(array $arguments, array $environment = []): Process
    {
        // Before the task: after it, a task taking raw tokens would get it too.
        $process = new Process([$this->castor, '--no-interaction', ...$arguments], self::PROJECT, $environment, timeout: 120);
        $process->run();

        return $process;
    }
}
