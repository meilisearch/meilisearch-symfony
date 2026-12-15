<?php

declare(strict_types=1);

namespace Meilisearch\Bundle\Command;

use Meilisearch\Bundle\Engine;
use Meilisearch\Exceptions\ExceptionInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'meilisearch:health', description: 'Check that the Meilisearch server is available', aliases: ['meili:health'])]
final class MeilisearchHealthCommand extends Command
{
    public function __construct(
        private readonly Engine $engine,
        private readonly string $url,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $health = $this->engine->health();
        } catch (ExceptionInterface $e) {
            $io->error(\sprintf('Meilisearch at %s is not available: %s', $this->url, $e->getMessage()));

            return 1;
        }

        if ('available' !== $health['status']) {
            $io->error(\sprintf('Meilisearch at %s reports status "%s"', $this->url, $health['status']));

            return 1;
        }

        // Availability is what `/health` says. `/version` needs the `version` action, so a key
        // without it must not turn a reachable server into a failed health check.
        try {
            $version = $this->engine->version()['pkgVersion'];
        } catch (ExceptionInterface) {
            $version = null;
        }

        $io->success(null !== $version
            ? \sprintf('Meilisearch at %s is available (v%s)', $this->url, $version)
            : \sprintf('Meilisearch at %s is available', $this->url));

        return 0;
    }
}
