<?php declare(strict_types=1);

namespace LaravelSmartOCR\Agent\Validation;

use LaravelSmartOCR\Agent\Profiles\DocumentProfile;

final class AgentValidator
{
    /**
     * Validate extracted data against a profile and optional developer rules.
     *
     * @param  array<string, mixed>    $data     Extracted field data
     * @param  DocumentProfile|null    $profile  Built-in document profile
     * @param  array<string, string>   $rules    Developer-provided Laravel-style rules
     * @return ValidationIssue[]
     */
    public function validate(array $data, ?DocumentProfile $profile, array $rules = []): array
    {
        $issues = [];

        if ($profile !== null) {
            $issues = array_merge($issues, $this->checkRequired($data, $profile->requiredFields()));
            $issues = array_merge($issues, $this->checkCrossFields($data, $profile->crossFieldChecks()));
        }

        if ($rules !== []) {
            $issues = array_merge($issues, $this->checkRules($data, $rules));
        }

        return $issues;
    }

    /** @return ValidationIssue[] */
    private function checkRequired(array $data, array $fields): array
    {
        $issues = [];
        foreach ($fields as $field) {
            if (empty($data[$field]) && $data[$field] !== 0 && $data[$field] !== 0.0) {
                $issues[] = new ValidationIssue(
                    field:    $field,
                    message:  "Required field '{$field}' is missing or empty",
                    severity: ValidationIssue::SEVERITY_ERROR,
                    type:     ValidationIssue::TYPE_MISSING,
                );
            }
        }
        return $issues;
    }

    /** @return ValidationIssue[] */
    private function checkCrossFields(array $data, array $checks): array
    {
        $issues = [];
        foreach ($checks as $checkName => $fn) {
            $error = $fn($data);
            if ($error !== null) {
                $issues[] = new ValidationIssue(
                    field:    $checkName,
                    message:  $error,
                    severity: ValidationIssue::SEVERITY_ERROR,
                    type:     ValidationIssue::TYPE_INCONSISTENT,
                );
            }
        }
        return $issues;
    }

    /**
     * Minimal Laravel-style rule processing (required, numeric, min, max, date).
     * @return ValidationIssue[]
     */
    private function checkRules(array $data, array $rules): array
    {
        $issues = [];

        foreach ($rules as $field => $ruleString) {
            $fieldRules = explode('|', $ruleString);
            $value      = $data[$field] ?? null;

            foreach ($fieldRules as $rule) {
                [$ruleName, $ruleParam] = array_pad(explode(':', $rule, 2), 2, null);

                switch ($ruleName) {
                    case 'required':
                        if ($value === null || $value === '') {
                            $issues[] = new ValidationIssue(
                                field:    $field,
                                message:  "Field '{$field}' is required",
                                severity: ValidationIssue::SEVERITY_ERROR,
                                type:     ValidationIssue::TYPE_MISSING,
                            );
                        }
                        break;

                    case 'numeric':
                        if ($value !== null && $value !== '' && ! is_numeric($value)) {
                            $issues[] = new ValidationIssue(
                                field:    $field,
                                message:  "Field '{$field}' must be numeric",
                                severity: ValidationIssue::SEVERITY_ERROR,
                                type:     ValidationIssue::TYPE_INVALID,
                            );
                        }
                        break;

                    case 'min':
                        if ($value !== null && is_numeric($value) && (float) $value < (float) $ruleParam) {
                            $issues[] = new ValidationIssue(
                                field:    $field,
                                message:  "Field '{$field}' must be at least {$ruleParam}",
                                severity: ValidationIssue::SEVERITY_ERROR,
                                type:     ValidationIssue::TYPE_INVALID,
                            );
                        }
                        break;

                    case 'max':
                        if ($value !== null && is_numeric($value) && (float) $value > (float) $ruleParam) {
                            $issues[] = new ValidationIssue(
                                field:    $field,
                                message:  "Field '{$field}' must be at most {$ruleParam}",
                                severity: ValidationIssue::SEVERITY_ERROR,
                                type:     ValidationIssue::TYPE_INVALID,
                            );
                        }
                        break;

                    case 'date':
                        if ($value !== null && $value !== '' && strtotime((string) $value) === false) {
                            $issues[] = new ValidationIssue(
                                field:    $field,
                                message:  "Field '{$field}' is not a valid date",
                                severity: ValidationIssue::SEVERITY_ERROR,
                                type:     ValidationIssue::TYPE_INVALID,
                            );
                        }
                        break;
                }
            }
        }

        return $issues;
    }
}
