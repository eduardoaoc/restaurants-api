<?php

namespace App\Exceptions\SetupWizard;

use RuntimeException;

/**
 * Domain errors of the first-time setup assistant, rendered as {"error": {"code", "message", ...}} by bootstrap/app.php.
 */
class SetupWizardException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $details
     */
    private function __construct(
        public readonly string $errorCode,
        public readonly int $status,
        string $message,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    public static function draftRevisionConflict(int $currentRevision): self
    {
        return new self('SETUP_WIZARD_REVISION_CONFLICT', 409, 'The setup was changed from another window. Reload it before saving.', ['current_revision' => $currentRevision]);
    }

    /** The structural answers (spaces, groups) are frozen once the plan was applied. */
    public static function alreadyApplied(): self
    {
        return new self('SETUP_WIZARD_ALREADY_APPLIED', 409, 'The restaurant setup was already applied with a different plan. Nothing was changed.');
    }

    /**
     * @param  array{zones: int, tables: int, layout_tables: int}  $existing
     */
    public static function existingConfiguration(array $existing): self
    {
        return new self('SETUP_EXISTING_CONFIGURATION', 409, 'This restaurant already has zones, tables or a floor layout. Nothing was changed; add tables explicitly or continue with what exists.', ['existing' => $existing]);
    }

    public static function layoutRevisionConflict(int $currentRevision): self
    {
        return new self('SETUP_LAYOUT_REVISION_CONFLICT', 409, 'The floor layout was changed by someone else. Reload and review the preview again. Nothing was changed.', ['current_revision' => $currentRevision]);
    }

    public static function layoutDoesNotFit(): self
    {
        return new self('SETUP_LAYOUT_LIMIT', 422, 'The layout would exceed the maximum number of tables. Nothing was changed.');
    }

    public static function notReadyToComplete(): self
    {
        return new self('SETUP_NOT_READY_TO_COMPLETE', 409, 'Apply the plan, or continue with the tables that already exist, before finishing.');
    }

    public function toResponseError(): array
    {
        return ['code' => $this->errorCode, 'message' => $this->getMessage(), ...$this->details];
    }
}
