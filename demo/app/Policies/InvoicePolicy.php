<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Invoice;
use App\Models\User;

final class InvoicePolicy
{
    /**
     * @var list<string>
     */
    private const array DEMO_EMAILS = [
        'demo@anagnosis.test',
        'reviewer@anagnosis.test',
    ];

    public function viewAny(User $user): bool
    {
        return $this->isDemoUser($user);
    }

    public function view(User $user, Invoice $invoice): bool
    {
        return $this->canAccessInvoice($user, $invoice);
    }

    public function create(User $user): bool
    {
        return $this->isDemoUser($user);
    }

    public function update(User $user, Invoice $invoice): bool
    {
        return $this->canAccessInvoice($user, $invoice);
    }

    public function delete(User $user, Invoice $invoice): bool
    {
        return $this->canAccessInvoice($user, $invoice);
    }

    private function canAccessInvoice(User $user, Invoice $invoice): bool
    {
        if (! $this->isDemoUser($user)) {
            return false;
        }

        if ($invoice->user_id === null) {
            return true;
        }

        if ((int) $invoice->user_id === (int) $user->getKey()) {
            return true;
        }

        if ($invoice->relationLoaded('user')) {
            $owner = $invoice->user;

            return $owner instanceof User && $this->isDemoUser($owner);
        }

        $ownerEmail = User::query()->whereKey($invoice->user_id)->value('email');

        return is_string($ownerEmail) && in_array($ownerEmail, self::DEMO_EMAILS, true);
    }

    private function isDemoUser(User $user): bool
    {
        return in_array((string) $user->email, self::DEMO_EMAILS, true);
    }
}
