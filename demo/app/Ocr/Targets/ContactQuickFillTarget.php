<?php

declare(strict_types=1);

namespace App\Ocr\Targets;

use App\Models\User;
use App\Models\Vendor;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Phoenixpev\Anagnosis\Targets\OcrField;
use Phoenixpev\Anagnosis\Targets\OcrTarget;

final class ContactQuickFillTarget extends OcrTarget
{
    /**
     * @var list<string>
     */
    private const array DEMO_EMAILS = [
        'demo@anagnosis.test',
        'reviewer@anagnosis.test',
    ];

    public function __construct()
    {
        parent::__construct('contact');
    }

    protected function configure(): void
    {
        $this->model(Vendor::class)
            ->label('Contact Quick-Fill')
            ->summaryColumn('name')
            ->fields([
                OcrField::make('name')
                    ->label('Contact / Vendor Name')
                    ->type('string')
                    ->required()
                    ->options(['max_length' => 191]),
                OcrField::make('email')
                    ->label('Email Address')
                    ->type('email')
                    ->nullable()
                    ->rules(['max:191']),
                OcrField::make('tax_ref')
                    ->label('Tax Reference')
                    ->type('string')
                    ->nullable()
                    ->sensitive()
                    ->pii()
                    ->options(['max_length' => 120])
                    ->help('Sensitive tax identifier — stripped before any external AI request.'),
                OcrField::make('country_code')
                    ->label('Country Code')
                    ->type('string')
                    ->nullable()
                    ->options(['max_length' => 2, 'uppercase' => true])
                    ->rules(['size:2']),
            ])
            ->authorize(static function (?Authenticatable $user, ?Model $existingModel, string $ability): bool {
                return $user instanceof User
                    && in_array((string) $user->email, self::DEMO_EMAILS, true);
            });
    }
}
