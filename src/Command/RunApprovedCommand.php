<?php

declare(strict_types=1);

namespace Acencyril\ToolGuardBundle\Command;

use Acencyril\ToolGuardBundle\Approval\Approval;
use Acencyril\ToolGuardBundle\Approval\ApprovalStore;
use Acencyril\ToolGuardBundle\Approval\Approver;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * tool-guard:run-approved — runs the calls a person approved somewhere else (in VIGIE), once each,
 * and sends back the result. Run it every minute (cron, Scheduler, a worker loop).
 */
#[AsCommand(name: 'tool-guard:run-approved', description: 'Run the held calls approved in VIGIE, once each')]
final class RunApprovedCommand extends Command
{
    public function __construct(private readonly ApprovalStore $store, private readonly Approver $approver)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $ran = 0;
        foreach ($this->store->all(Approval::APPROVED, 500) as $a) {
            if (!$a->queued) {
                continue;
            }
            try {
                $done = $this->approver->runApproved($a->id);
                ++$ran;
                $io->writeln(sprintf('%s %s: %s', $done->id, $done->tool, $done->result));
            } catch (\LogicException|\InvalidArgumentException $e) {
                $io->writeln(sprintf('%s %s: not run (%s)', $a->id, $a->tool, $e->getMessage()));
            }
        }
        if ($output->isVerbose() || $ran > 0) {
            $io->writeln(sprintf('%d approved call(s) run.', $ran));
        }

        return Command::SUCCESS;
    }
}
