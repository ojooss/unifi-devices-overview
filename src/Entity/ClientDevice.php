<?php

namespace App\Entity;

use App\Repository\ClientDeviceRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ClientDeviceRepository::class)]
#[ORM\UniqueConstraint(name: 'uq_client_device_mac', columns: ['mac_address'])]
#[ORM\Index(name: 'idx_seen_at', columns: ['seen_at'])]
#[ORM\Index(name: 'idx_network', columns: ['network_id'])]
class ClientDevice
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Network::class, inversedBy: 'clientDevices')]
    #[ORM\JoinColumn(nullable: true)]
    private ?Network $network = null;

    #[ORM\Column(length: 15)]
    private string $ipAddress = '';

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $hostname = null;

    /** fixed | dynamic */
    #[ORM\Column(length: 10)]
    private string $ipType = 'dynamic';

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $leaseExpiresAt = null;

    /** Zeitpunkt des letzten Imports */
    #[ORM\Column]
    private \DateTimeImmutable $lastUpdatedAt;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $customName = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $remark = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $unifiAlias = null;

    /** @var list<string>|null open web ports (80, 8080, 443) found by the last scan */
    #[ORM\Column(type: 'simple_array', nullable: true)]
    private ?array $webPorts = null;

    public function __construct(
        #[ORM\Column(length: 17)]
        private string $macAddress, /** Timestamp aus Support-Dateiname */
        #[ORM\Column]
        private \DateTimeImmutable $seenAt
    ) {
        $this->lastUpdatedAt = new \DateTimeImmutable();
    }

    public function update(
        ?Network $network,
        string $ipAddress,
        ?string $hostname,
        string $ipType,
        ?\DateTimeImmutable $leaseExpiresAt,
        \DateTimeImmutable $now,
        \DateTimeImmutable $seenAt,
        ?string $unifiAlias = null,
    ): void {
        $this->network = $network;
        $this->ipAddress = $ipAddress;
        $this->hostname = $hostname;
        $this->ipType = $ipType;
        $this->leaseExpiresAt = $leaseExpiresAt;
        $this->lastUpdatedAt = $now;
        $this->seenAt = $seenAt;
        $this->unifiAlias = $unifiAlias;
    }

    /**
     * Applies data from a UniFi API scan. In contrast to update() it keeps values
     * the API does not provide (hostname, lease expiry) and never moves the
     * observation time backwards: an older scan result only refreshes the metadata.
     */
    public function updateFromScan(
        ?Network $network,
        string $ipAddress,
        ?string $hostname,
        string $ipType,
        \DateTimeImmutable $now,
        \DateTimeImmutable $seenAt,
        ?string $unifiAlias,
    ): void {
        $this->lastUpdatedAt = $now;
        $this->ipType = $ipType;

        if ($hostname !== null) {
            $this->hostname = $hostname;
        }
        if ($unifiAlias !== null) {
            $this->unifiAlias = $unifiAlias;
        }

        if ($seenAt >= $this->seenAt) {
            $this->seenAt = $seenAt;
            $this->network = $network ?? $this->network;
            if ($ipAddress !== '') {
                $this->ipAddress = $ipAddress;
            }
        }
    }

    public function setIpType(string $ipType): void
    {
        $this->ipType = $ipType;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getNetwork(): ?Network
    {
        return $this->network;
    }

    public function getMacAddress(): string
    {
        return $this->macAddress;
    }

    public function getIpAddress(): string
    {
        return $this->ipAddress;
    }

    public function getHostname(): ?string
    {
        return $this->hostname;
    }

    public function getIpType(): string
    {
        return $this->ipType;
    }

    public function getLeaseExpiresAt(): ?\DateTimeImmutable
    {
        return $this->leaseExpiresAt;
    }

    public function getSeenAt(): \DateTimeImmutable
    {
        return $this->seenAt;
    }

    public function getLastUpdatedAt(): \DateTimeImmutable
    {
        return $this->lastUpdatedAt;
    }

    public function getCustomName(): ?string
    {
        return $this->customName;
    }

    public function setCustomName(?string $customName): void
    {
        $this->customName = $customName;
    }

    public function getRemark(): ?string
    {
        return $this->remark;
    }

    public function setRemark(?string $remark): void
    {
        $this->remark = $remark;
    }

    /**
     * @param list<int> $ports
     */
    public function setWebPorts(array $ports): void
    {
        $this->webPorts = $ports === [] ? null : array_map(strval(...), $ports);
    }

    /**
     * Link target for the IP address: https on 443, otherwise http on 80 or 8080.
     */
    public function getWebUrl(): ?string
    {
        $ports = array_map(intval(...), $this->webPorts ?? []);
        if ($this->ipAddress === '') {
            return null;
        }

        return match (true) {
            \in_array(443, $ports, true) => sprintf('https://%s', $this->ipAddress),
            \in_array(80, $ports, true) => sprintf('http://%s', $this->ipAddress),
            \in_array(8080, $ports, true) => sprintf('http://%s:8080', $this->ipAddress),
            default => null,
        };
    }

    public function getUnifiAlias(): ?string
    {
        return $this->unifiAlias;
    }
}
