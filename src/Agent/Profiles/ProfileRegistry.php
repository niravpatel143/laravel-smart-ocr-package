<?php declare(strict_types=1);

namespace LaravelSmartOCR\Agent\Profiles;

final class ProfileRegistry
{
    /** @var array<string, DocumentProfile> */
    private array $profiles = [];

    public function __construct()
    {
        $this->register(new InvoiceProfile());
        $this->register(new ReceiptProfile());
        $this->register(new PurchaseOrderProfile());
        $this->register(new ContractProfile());
        $this->register(new BankStatementProfile());
        $this->register(new IdDocumentProfile());
    }

    public function register(DocumentProfile $profile): void
    {
        $this->profiles[$profile->type()] = $profile;
    }

    public function get(string $type): ?DocumentProfile
    {
        return $this->profiles[$type] ?? null;
    }

    public function has(string $type): bool
    {
        return isset($this->profiles[$type]);
    }

    /** @return string[] */
    public function types(): array
    {
        return array_keys($this->profiles);
    }
}
