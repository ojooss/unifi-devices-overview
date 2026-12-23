<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\ClientDeviceRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:device:release-fixed',
    description: 'Mark a device as no longer fixed, so the scan stops restoring its reservation',
)]
class ReleaseFixedIpCommand extends Command
{
    public function __construct(
        private readonly ClientDeviceRepository $devices,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('mac', InputArgument::REQUIRED, 'MAC address of the device, e.g. aa:bb:cc:dd:ee:ff');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $mac = strtolower(trim((string) $input->getArgument('mac')));

        $device = $this->devices->findOneBy(['macAddress' => $mac]);
        if ($device === null) {
            $io->error(sprintf('No device with MAC address %s.', $mac));

            return Command::FAILURE;
        }

        $device->setIpType('dynamic');
        $this->em->flush();
        $io->success(sprintf(
            '%s is now stored as dynamic. Remove the fixed IP in UniFi if you have not already.',
            $mac,
        ));

        return Command::SUCCESS;
    }
}
