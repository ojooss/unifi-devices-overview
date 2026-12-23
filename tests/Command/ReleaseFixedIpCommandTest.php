<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\ReleaseFixedIpCommand;
use App\Entity\ClientDevice;
use App\Repository\ClientDeviceRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class ReleaseFixedIpCommandTest extends TestCase
{
    public function testMarksDeviceAsDynamic(): void
    {
        $device = new ClientDevice('aa:bb:cc:dd:ee:ff', new \DateTimeImmutable('2026-01-01'));
        $device->setIpType('fixed');

        $repo = $this->createMock(ClientDeviceRepository::class);
        $repo->expects($this->once())
            ->method('findOneBy')
            ->with(['macAddress' => 'aa:bb:cc:dd:ee:ff'])
            ->willReturn($device);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())->method('flush');

        $tester = new CommandTester(new ReleaseFixedIpCommand($repo, $em));

        $this->assertSame(0, $tester->execute(['mac' => 'AA:BB:CC:DD:EE:FF']));
        $this->assertSame('dynamic', $device->getIpType());
    }

    public function testFailsForUnknownDevice(): void
    {
        $repo = $this->createStub(ClientDeviceRepository::class);
        $repo->method('findOneBy')->willReturn(null);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->never())->method('flush');

        $tester = new CommandTester(new ReleaseFixedIpCommand($repo, $em));

        $this->assertSame(1, $tester->execute(['mac' => 'aa:bb:cc:dd:ee:ff']));
    }
}
