<?php

declare(strict_types=1);

namespace Castor\Docker\Service;

use Castor\Attribute\AsRawTokens;
use Castor\Attribute\AsTask;

use function Castor\context;
use function Castor\Docker\docker_exit_code;

class SymfonyService extends PHPService
{
    private string $twigCsFixerVersion = '*';

    public function withTwigCsFixerVersion(string $version): static
    {
        $this->twigCsFixerVersion = $version;
        return $this;
    }

    public function getTasks(): iterable
    {
        yield from parent::getTasks();

        yield [
            'task' => new AsTask('cache-clear', $this->name, 'Clear the application cache'),
            'function' => function (bool $warm = true): void {
                $this->runInBuilder(['rm', '-rf', 'var/cache']);

                if ($warm) {
                    $this->runInBuilder(['php', 'bin/console', 'cache:warm']);
                }
            },
        ];

        yield [
            'task' => new AsTask('cache-warmup', $this->name, 'Warm up the application cache'),
            'function' => function (): void {
                $this->runInBuilder(['php', 'bin/console', 'cache:warm']);
            },
        ];

        yield [
            'task' => new AsTask('fixtures', $this->name . ':db', 'Load the fixtures'),
            'function' => function (): void {
                $this->runInBuilder(['php', 'bin/console', 'doctrine:fixture:load']);
            },
        ];

        yield [
            'task' => new AsTask('migrate', $this->name . ':db', 'Migrate the database schema'),
            'function' => function (): void {
                $this->runInBuilder(['php', 'bin/console', 'doctrine:database:create', '--if-not-exists']);
                $this->runInBuilder(['php', 'bin/console', 'doctrine:migration:migrate', '-n', '--allow-no-migration', '--all-or-nothing']);
            },
        ];

        yield [
            'task' => new AsTask('symfony', $this->name, 'Run a Symfony console command'),
            'function' => function (#[AsRawTokens] array $args): int {
                /** @var list<string> $args */
                return docker_exit_code(
                    ['php', 'bin/console', ...$args],
                    $this->getBuilderServiceName(),
                    workDir: $this->getBuilderWorkingDirectory(),
                );
            },
        ];

        yield [
            'task' => new AsTask('twig-cs', $this->name . ':qa', 'Fix the Twig coding style'),
            'function' => fn(bool $dryRun = false): int => $this->getQaToolRunner(context())->run(
                'twig-cs-fixer',
                ['vincentlanglet/twig-cs-fixer' => $this->twigCsFixerVersion],
                $dryRun ? [] : ['--fix'],
            ),
        ];
    }
}
