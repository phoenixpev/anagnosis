<?php

declare(strict_types=1);

namespace App\Ocr\Targets;

use App\Models\Address;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Tag;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Phoenixpev\Anagnosis\Targets\OcrField;
use Phoenixpev\Anagnosis\Targets\OcrRelation;
use Phoenixpev\Anagnosis\Targets\OcrTarget;

final class InvoiceTarget extends OcrTarget
{
    private const float MATH_TOLERANCE = 0.01;

    protected function configure(): void
    {
        $this->model(Invoice::class)
            ->label('Invoice')
            ->summaryColumn('invoice_number')
            ->provenanceColumn('ocr_provenance')
            ->fields([
                OcrField::make('invoice_number')
                    ->label('Invoice Number')
                    ->type('string')
                    ->required()
                    ->options(['max_length' => 120]),
                OcrField::make('issued_at')
                    ->label('Issued Date')
                    ->type('date')
                    ->nullable(),
                OcrField::make('due_at')
                    ->label('Due Date')
                    ->type('date')
                    ->nullable(),
                OcrField::make('currency')
                    ->label('Currency')
                    ->type('string')
                    ->nullable(false)
                    ->default('GBP')
                    ->options(['max_length' => 3, 'uppercase' => true])
                    ->rules(['size:3']),
                OcrField::make('subtotal')
                    ->label('Subtotal')
                    ->type('money')
                    ->nullable(false)
                    ->default('0.00')
                    ->options(['scale' => 2, 'min' => 0]),
                OcrField::make('tax_amount')
                    ->label('Tax Amount')
                    ->type('money')
                    ->nullable(false)
                    ->default('0.00')
                    ->options(['scale' => 2, 'min' => 0]),
                OcrField::make('total_amount')
                    ->label('Total Amount')
                    ->type('money')
                    ->nullable(false)
                    ->default('0.00')
                    ->options(['scale' => 2, 'min' => 0]),
                OcrField::make('tax_ref')
                    ->label('Tax Reference')
                    ->type('string')
                    ->nullable()
                    ->sensitive()
                    ->pii()
                    ->options(['max_length' => 120])
                    ->help('Synthetic sensitive tax reference — stripped before any external AI request.'),
                OcrField::make('notes')
                    ->label('Notes')
                    ->type('text')
                    ->nullable(),
            ])
            ->relations([
                OcrRelation::belongsTo('vendor')
                    ->label('Vendor')
                    ->model(Vendor::class)
                    ->displayColumn('name')
                    ->searchColumns(['name', 'slug', 'email'])
                    ->allowCreate()
                    ->nullable()
                    ->fields([
                        OcrField::make('name')
                            ->label('Vendor Name')
                            ->type('string')
                            ->required()
                            ->options(['max_length' => 191]),
                        OcrField::make('slug')
                            ->label('Slug')
                            ->type('string')
                            ->nullable()
                            ->options(['max_length' => 191]),
                        OcrField::make('email')
                            ->label('Email')
                            ->type('email')
                            ->nullable()
                            ->rules(['max:191']),
                        OcrField::make('tax_ref')
                            ->label('Vendor Tax Reference')
                            ->type('string')
                            ->nullable()
                            ->sensitive()
                            ->pii()
                            ->options(['max_length' => 120]),
                        OcrField::make('country_code')
                            ->label('Country Code')
                            ->type('string')
                            ->nullable()
                            ->options(['max_length' => 2, 'uppercase' => true])
                            ->rules(['size:2']),
                    ]),
                OcrRelation::hasOne('address')
                    ->label('Billing Address')
                    ->model(Address::class)
                    ->nullable()
                    ->fields([
                        OcrField::make('line1')
                            ->label('Address Line 1')
                            ->type('string')
                            ->nullable()
                            ->rules(['required_with:address'])
                            ->options(['max_length' => 191]),
                        OcrField::make('line2')
                            ->label('Address Line 2')
                            ->type('string')
                            ->nullable()
                            ->options(['max_length' => 191]),
                        OcrField::make('city')
                            ->label('City')
                            ->type('string')
                            ->nullable()
                            ->options(['max_length' => 120]),
                        OcrField::make('postal_code')
                            ->label('Postal Code')
                            ->type('string')
                            ->nullable()
                            ->options(['max_length' => 32]),
                        OcrField::make('country_code')
                            ->label('Country Code')
                            ->type('string')
                            ->nullable()
                            ->options(['max_length' => 2, 'uppercase' => true])
                            ->rules(['size:2']),
                    ]),
                OcrRelation::hasMany('items')
                    ->label('Line Items')
                    ->model(InvoiceItem::class)
                    ->fields([
                        OcrField::make('description')
                            ->label('Description')
                            ->type('string')
                            ->required()
                            ->options(['max_length' => 255]),
                        OcrField::make('quantity')
                            ->label('Quantity')
                            ->type('decimal')
                            ->nullable(false)
                            ->default('1')
                            ->options(['scale' => 3, 'min' => 0]),
                        OcrField::make('unit_price')
                            ->label('Unit Price')
                            ->type('money')
                            ->nullable(false)
                            ->default('0.00')
                            ->options(['scale' => 2, 'min' => 0]),
                        OcrField::make('line_total')
                            ->label('Line Total')
                            ->type('money')
                            ->nullable(false)
                            ->default('0.00')
                            ->options(['scale' => 2, 'min' => 0]),
                    ]),
                OcrRelation::belongsToMany('tags')
                    ->label('Tags')
                    ->model(Tag::class)
                    ->displayColumn('name')
                    ->searchColumns(['name', 'slug'])
                    ->allowCreate()
                    ->fields([
                        OcrField::make('name')
                            ->label('Tag Name')
                            ->type('string')
                            ->required()
                            ->options(['max_length' => 120]),
                        OcrField::make('slug')
                            ->label('Slug')
                            ->type('string')
                            ->nullable()
                            ->options(['max_length' => 120]),
                        OcrField::make('color')
                            ->label('Color')
                            ->type('string')
                            ->nullable()
                            ->options(['max_length' => 32]),
                    ]),
            ])
            ->computed('items_sum', static function (array $parsedData): ?string {
                $items = $parsedData['items'] ?? null;

                if (! is_array($items) || $items === []) {
                    return null;
                }

                return self::sumItemTotals($items);
            })
            ->validateAfter(static function (array $parsedData, array $context): array {
                $warnings = [];
                $subtotal = self::toNumericString($parsedData['subtotal'] ?? null);
                $taxAmount = self::toNumericString($parsedData['tax_amount'] ?? null);
                $totalAmount = self::toNumericString($parsedData['total_amount'] ?? null);

                $computed = is_array($context['computed_values'] ?? null) ? $context['computed_values'] : [];
                $itemsSum = self::toNumericString($computed['items_sum'] ?? null);

                if ($itemsSum === null && is_array($parsedData['items'] ?? null) && $parsedData['items'] !== []) {
                    $itemsSum = self::sumItemTotals($parsedData['items']);
                }

                if ($itemsSum !== null && $subtotal !== null && ! self::amountsMatch($itemsSum, $subtotal)) {
                    $warnings['subtotal'][] = [
                        'code' => 'math_mismatch',
                        'message' => "Line items sum ({$itemsSum}) does not match subtotal ({$subtotal}).",
                    ];
                }

                if ($subtotal !== null && $totalAmount !== null) {
                    $expectedTotal = self::addAmounts($subtotal, $taxAmount ?? '0.00');

                    if (! self::amountsMatch($expectedTotal, $totalAmount)) {
                        $warnings['total_amount'][] = [
                            'code' => 'math_mismatch',
                            'message' => "Subtotal + tax ({$expectedTotal}) does not match total ({$totalAmount}).",
                        ];
                    }
                }

                return [
                    'errors' => [],
                    'warnings' => $warnings,
                ];
            })
            ->duplicateCheck(static function (array $parsedData, ?Model $existingModel): ?array {
                $invoiceNumber = $parsedData['invoice_number'] ?? null;

                if (! is_string($invoiceNumber) || trim($invoiceNumber) === '') {
                    return null;
                }

                $query = Invoice::query()->where('invoice_number', '=', trim($invoiceNumber));
                $matchedOn = ['invoice_number'];

                // Scope strictly by vendor_id when supplied in $parsedData.
                // Note: TargetPersister::commit() passes only allowed scalar fields to checkDuplicate(),
                // so when vendor_id is absent this falls back to invoice_number matching.
                $vendorId = $parsedData['vendor_id'] ?? $parsedData['vendor'] ?? null;
                if (is_int($vendorId) || (is_string($vendorId) && trim($vendorId) !== '')) {
                    $query->where('vendor_id', '=', $vendorId);
                    array_unshift($matchedOn, 'vendor_id');
                }

                if ($existingModel !== null && $existingModel->getKey() !== null) {
                    $query->whereKeyNot($existingModel->getKey());
                }

                $duplicate = $query->first();

                if (! $duplicate instanceof Invoice) {
                    return null;
                }

                return [
                    'model_type' => Invoice::class,
                    'model_id' => (string) $duplicate->getKey(),
                    'summary' => $duplicate->invoice_number,
                    'matched_on' => implode(',', $matchedOn),
                ];
            })
            ->authorize(static function (?Authenticatable $user, ?Model $existingModel, string $ability): bool {
                if (! $user instanceof User) {
                    return false;
                }

                if ($existingModel instanceof Invoice) {
                    return Gate::forUser($user)->allows($ability, $existingModel);
                }

                if ($existingModel !== null) {
                    return false;
                }

                // InvoicePolicy::view/update/delete require an Invoice instance; map model-less checks safely.
                $classAbility = match ($ability) {
                    'view' => 'viewAny',
                    'update' => 'create',
                    'delete' => null,
                    default => $ability,
                };

                return $classAbility !== null
                    && Gate::forUser($user)->allows($classAbility, Invoice::class);
            });
    }

    /**
     * @param  array<array-key, mixed>  $items
     */
    private static function sumItemTotals(array $items): ?string
    {
        $sum = '0.00';
        $hasNumericItem = false;

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $lineTotal = self::toNumericString($item['line_total'] ?? null);

            if ($lineTotal === null) {
                continue;
            }

            $hasNumericItem = true;
            $sum = self::addAmounts($sum, $lineTotal);
        }

        return $hasNumericItem ? $sum : null;
    }

    private static function toNumericString(mixed $value): ?string
    {
        if (is_int($value)) {
            return number_format((float) $value, 2, '.', '');
        }

        if (is_float($value) && is_finite($value)) {
            return number_format($value, 2, '.', '');
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            if ($trimmed !== '' && is_numeric($trimmed)) {
                if (function_exists('bcadd')) {
                    return bcadd($trimmed, '0', 2);
                }

                return number_format((float) $trimmed, 2, '.', '');
            }
        }

        return null;
    }

    private static function addAmounts(string $left, string $right): string
    {
        if (function_exists('bcadd')) {
            return bcadd($left, $right, 2);
        }

        return number_format((float) $left + (float) $right, 2, '.', '');
    }

    private static function amountsMatch(string $left, string $right): bool
    {
        if (function_exists('bcsub')) {
            $diff = ltrim(bcsub($left, $right, 2), '-');

            return bccomp($diff, number_format(self::MATH_TOLERANCE, 2, '.', ''), 2) <= 0;
        }

        return abs((float) $left - (float) $right) <= self::MATH_TOLERANCE;
    }
}
