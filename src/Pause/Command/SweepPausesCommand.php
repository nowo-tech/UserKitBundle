<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause\Command;

use Nowo\UserKitBundle\Pause\AccountPauseManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function in_array;
use function sprintf;

/**
 * 1.25.0 (optional): clears the pauses that ended on their own and dispatches one `AccountPauseEndedEvent` each, for
 * hosts that want that event on time rather than on the account's next request (Q-UP-2). Not needed for correctness:
 * a pause ends at its exact instant whether or not this runs. Batches of `--batch-size` rows per profile, until none is
 * left or `--max-batches` is reached; safe to run while the lazy end clears rows too (one event per pause).
 */
#[AsCommand(name: self::NAME, description: 'Clear the account pauses that ended on their own')]
final class SweepPausesCommand extends Command
{
    public const NAME = 'nowo:user-kit:pause:sweep';

    /**
     * @param list<string> $profiles profiles that enable the pause
     */
    public function __construct(
        private readonly AccountPauseManagerInterface $pauses,
        private readonly array $profiles,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('profile', InputArgument::OPTIONAL, 'Only this UserKit profile')
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Rows cleared per batch', '500')
            ->addOption('max-batches', null, InputOption::VALUE_REQUIRED, 'Batches per profile at most', '1000');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io      = new SymfonyStyle($input, $output);
        $batch   = (int) $input->getOption('batch-size');
        $batches = (int) $input->getOption('max-batches');
        if ($batch < 1 || $batch > 10000 || $batches < 1) {
            $io->error('--batch-size must be between 1 and 10000 and --max-batches at least 1.');

            return Command::INVALID;
        }
        $only     = $input->getArgument('profile');
        $profiles = $only === null ? $this->profiles : [(string) $only];
        foreach ($profiles as $profile) {
            if ($only !== null && !in_array($profile, $this->profiles, true)) {
                $io->error(sprintf('The profile "%s" does not enable the account pause.', $profile));

                return Command::INVALID;
            }
        }
        $total = 0;
        foreach ($profiles as $profile) {
            for ($round = 0; $round < $batches; ++$round) {
                $cleared = $this->pauses->sweep($profile, $batch);
                $total += $cleared;
                if ($cleared < $batch) {
                    break;
                }
            }
        }
        $io->success(sprintf('Cleared %d ended account pause(s).', $total));

        return Command::SUCCESS;
    }
}
