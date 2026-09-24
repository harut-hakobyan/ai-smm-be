<?php
declare(strict_types=1);
namespace App\Support;
use App\Models\Tenant;
use RuntimeException;

final class CurrentTenant
{
    private ?Tenant $tenant = null;

    public function set(Tenant $tenant): void { $this->tenant = $tenant; }
    public function get(): Tenant
    {
        return $this->tenant ?? throw new RuntimeException('No tenant is active for this request.');
    }
    public function id(): int { return (int) $this->get()->getKey(); }
    public function clear(): void { $this->tenant = null; }
}
