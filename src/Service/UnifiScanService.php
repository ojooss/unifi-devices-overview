<?php

namespace App\Service;

use App\Entity\ClientDevice;
use App\Entity\Network;
use App\Repository\ClientDeviceRepository;
use App\Repository\NetworkRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

class UnifiScanService
{
    private bool $firmwareRead = false;
    private ?string $firmware = null;

    public function __construct(
        private readonly UnifiApiClient $apiClient,
        private readonly EntityManagerInterface $em,
        private readonly NetworkRepository $networkRepository,
        private readonly ClientDeviceRepository $deviceRepository,
        private readonly LoggerInterface $logger,
        private readonly WebPortProbe $portProbe,
        private readonly bool $restoreFixedIp = false,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->apiClient->isConfigured();
    }

    /**
     * Queries the Dream Machine, creates new devices and updates known ones (matched by MAC).
     * Devices missing from the response are left untouched.
     *
     * With restoreFixedIp enabled the database is the reference for fixed addresses: a device stored
     * as "fixed" whose reservation the controller no longer has gets it back, and stays "fixed" here.
     *
     * @return array{created: int, updated: int, restored: int, notes: list<string>}
     * @throws \RuntimeException when the Dream Machine cannot be queried
     */
    public function scan(): array
    {
        // Fetch first so that nothing is written when the controller is unreachable.
        $clients = $this->apiClient->fetchClients();
        $reported = [];
        $networks = $this->syncNetworks($reported);

        $devices = [];
        foreach ($this->deviceRepository->findAll() as $device) {
            $devices[$device->getMacAddress()] = $device;
        }

        $now = new \DateTimeImmutable();
        $created = 0;
        $updated = 0;
        $restored = 0;
        $notes = [];
        /** @var array<string, ClientDevice> $scanned */
        $scanned = [];

        foreach ($clients as $client) {
            $device = $devices[$client['mac']] ?? null;
            if ($device === null) {
                $device = new ClientDevice($client['mac'], $client['seenAt']);
                $devices[$client['mac']] = $device;
                $created++;
            } else {
                $updated++;
            }

            $keepFixed = false;
            if ($this->restoreFixedIp && !$client['fixed'] && $device->getIpType() === 'fixed') {
                $keepFixed = $this->restoreReservation($device, $client, $clients, $reported, $notes);
                $restored += $keepFixed ? 1 : 0;
            }

            $device->updateFromScan(
                $client['network'] !== null ? ($networks[$client['network']] ?? null) : null,
                $keepFixed ? '' : $client['ip'],
                $client['hostname'],
                $client['fixed'] || $keepFixed ? 'fixed' : 'dynamic',
                $now,
                $client['seenAt'],
                $client['name'],
            );
            $this->em->persist($device);
            $scanned[$client['mac']] = $device;
        }

        $this->probeWebPorts($scanned);
        $this->em->flush();

        return ['created' => $created, 'updated' => $updated, 'restored' => $restored, 'notes' => $notes];
    }

    /**
     * Switches the reservation back on for a device the database knows as fixed.
     * Returns true when the controller now holds the reservation again.
     *
     * @param array<string, mixed> $client
     * @param list<array<string, mixed>> $clients
     * @param list<array<string, mixed>> $reported
     * @param list<string> $notes receives a line for every restored reservation
     */
    private function restoreReservation(
        ClientDevice $device,
        array $client,
        array $clients,
        array $reported,
        array &$notes,
    ): bool {
        $mac = $device->getMacAddress();
        $ip = $device->getIpAddress();
        $id = $client['id'] ?? null;
        $networkId = $client['networkId'] ?? $this->networkIdFor($ip, $reported);

        if ($ip === '' || $id === null || $networkId === null) {
            $this->logger->warning(
                'Cannot restore fixed IP of {mac}: address, client id or network unknown.',
                ['mac' => $mac],
            );

            return false;
        }

        foreach ($clients as $other) {
            if ($other['mac'] !== $mac && $other['fixed'] && ($other['fixedIp'] ?: $other['ip']) === $ip) {
                $this->logger->warning('Cannot restore fixed IP {ip} of {mac}: reserved for {other}.', [
                    'ip' => $ip,
                    'mac' => $mac,
                    'other' => $other['mac'],
                ]);

                return false;
            }
        }

        try {
            $this->apiClient->setFixedIp($id, $ip, $networkId);
        } catch (\RuntimeException $e) {
            $this->logger->error('Could not restore fixed IP {ip} of {mac}: {message}', [
                'ip' => $ip,
                'mac' => $mac,
                'message' => $e->getMessage(),
            ]);

            return false;
        }

        $context = [
            'ip' => $ip,
            'mac' => $mac,
            'name' => $client['name'] ?? $client['hostname'] ?? '-',
            'firmware' => $this->firmwareVersion(),
        ];
        $this->logger->warning('Restored the fixed IP {ip} of {mac} ({name}); UniFi firmware {firmware}.', $context);
        $notes[] = sprintf(
            'Restored fixed IP %s of %s (%s); UniFi firmware %s.',
            $context['ip'],
            $context['mac'],
            $context['name'],
            $context['firmware'],
        );

        return true;
    }

    private function firmwareVersion(): string
    {
        if (!$this->firmwareRead) {
            $this->firmwareRead = true;
            try {
                $this->firmware = $this->apiClient->fetchFirmwareVersion();
            } catch (\RuntimeException) {
                $this->firmware = null;
            }
        }

        return $this->firmware ?? 'unknown';
    }

    /**
     * @param list<array<string, mixed>> $reported
     */
    private function networkIdFor(string $ip, array $reported): ?string
    {
        $long = ip2long($ip);
        foreach ($reported as $network) {
            if ($long === false || $network['id'] === null) {
                continue;
            }
            [$address, $prefix] = explode('/', $network['subnet']);
            $mask = (int) $prefix === 0 ? 0 : (~0 << (32 - (int) $prefix)) & 0xFFFFFFFF;
            if (($long & $mask) === (ip2long($address) & $mask)) {
                return $network['id'];
            }
        }

        return null;
    }

    /**
     * @param array<string, ClientDevice> $devices
     */
    private function probeWebPorts(array $devices): void
    {
        $ips = array_map(static fn (ClientDevice $d): string => $d->getIpAddress(), $devices);
        $open = $this->portProbe->probe(array_values($ips));

        foreach ($devices as $device) {
            $device->setWebPorts($open[$device->getIpAddress()] ?? []);
        }
    }

    /**
     * Creates or updates the networks reported by the controller.
     * A failure here is not fatal: devices are then matched against the networks already stored.
     *
     * @param list<array<string, mixed>> $reportedNetworks receives the networks as the controller reports them
     * @return array<string, Network> keyed by network name
     */
    private function syncNetworks(array &$reportedNetworks): array
    {
        $networks = [];
        foreach ($this->networkRepository->findAll() as $network) {
            $networks[$network->getName()] = $network;
        }

        try {
            $reported = $this->apiClient->fetchNetworks();
            $reportedNetworks = $reported;
        } catch (\RuntimeException $e) {
            $this->logger->warning('Could not read networks from UniFi: {message}', ['message' => $e->getMessage()]);

            return $networks;
        }

        foreach ($reported as $item) {
            $network = $networks[$item['name']] ?? new Network($item['name'], $item['subnet']);
            $network->setSubnet($item['subnet']);
            $network->setDhcpRange($item['rangeStart'], $item['rangeEnd']);
            $this->em->persist($network);
            $networks[$item['name']] = $network;
        }

        return $networks;
    }
}
