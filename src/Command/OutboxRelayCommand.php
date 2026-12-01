<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\OutboxRelayService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:outbox:relay',
    description: 'Relay unpublished order outbox events to RabbitMQ',
)]
final class OutboxRelayCommand extends Command
{
    public function __construct(
        private readonly OutboxRelayService $outboxRelayService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'limit',
            null,
            InputOption::VALUE_REQUIRED,
            'Maximum number of unpublished outbox events to relay',
            '100',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $rawLimit = $input->getOption('limit');
        $limit = filter_var($rawLimit, \FILTER_VALIDATE_INT);

        if ($limit === false || $limit <= 0) {
            $io->error('The "--limit" option must be a positive integer.');

            return Command::FAILURE;
        }

        $publishedCount = $this->outboxRelayService->relayPending($limit);

        $io->success(sprintf('Relayed %d outbox event(s).', $publishedCount));

        return Command::SUCCESS;
    }
}
