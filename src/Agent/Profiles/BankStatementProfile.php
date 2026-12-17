<?php declare(strict_types=1);

namespace LaravelSmartOCR\Agent\Profiles;

final class BankStatementProfile implements DocumentProfile
{
    public function type(): string { return 'bank_statement'; }

    public function extractionSchema(): array
    {
        return [
            'account_holder'    => ['type' => 'string', 'description' => 'Account holder name'],
            'account_number'    => ['type' => 'string', 'description' => 'Account number'],
            'bank_name'         => ['type' => 'string', 'description' => 'Bank name'],
            'statement_period'  => ['type' => 'string', 'description' => 'Statement period or date range'],
            'opening_balance'   => ['type' => 'number', 'description' => 'Opening balance'],
            'closing_balance'   => ['type' => 'number', 'description' => 'Closing balance'],
            'total_credits'     => ['type' => 'number', 'description' => 'Total credits or deposits'],
            'total_debits'      => ['type' => 'number', 'description' => 'Total debits or withdrawals'],
            'currency'          => ['type' => 'string', 'description' => 'Currency'],
        ];
    }

    public function requiredFields(): array
    {
        return ['account_holder', 'bank_name', 'statement_period'];
    }

    public function crossFieldChecks(): array
    {
        return [
            'balance_reconciliation' => function (array $data): ?string {
                $opening = $this->toFloat($data['opening_balance'] ?? null);
                $credits = $this->toFloat($data['total_credits'] ?? null);
                $debits  = $this->toFloat($data['total_debits'] ?? null);
                $closing = $this->toFloat($data['closing_balance'] ?? null);

                if ($opening === null || $credits === null || $debits === null || $closing === null) {
                    return null;
                }

                $expected = round($opening + $credits - $debits, 2);
                if (abs($expected - $closing) > 0.02) {
                    return "Closing balance ({$closing}) does not reconcile: {$opening} + {$credits} - {$debits} = {$expected}";
                }

                return null;
            },
        ];
    }

    public function failureSuggestions(): array
    {
        return [
            'Verify account holder name is captured',
            'Confirm statement period dates are present',
        ];
    }

    private function toFloat(mixed $value): ?float
    {
        if ($value === null || $value === '') return null;
        $clean = preg_replace('/[^0-9.\-]/', '', (string) $value);
        return is_numeric($clean) ? (float) $clean : null;
    }
}
