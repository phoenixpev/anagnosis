<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Phoenixpev\Anagnosis\Exceptions\OcrException;
use Phoenixpev\Anagnosis\Models\OcrDocument;
use Phoenixpev\Anagnosis\Models\OcrDossier;

/**
 * Owner-scoped CRUD actions for multi-document dossiers.
 */
final class DossierCrudActions
{
    /**
     * @return Collection<int, OcrDossier>
     */
    public function index(?Authenticatable $user = null): Collection
    {
        $owner = $this->requireOwner($user);

        return $this->scopedQuery($owner)
            ->withCount('documents')
            ->latest('created_at')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function store(array $attributes, ?Authenticatable $user = null): OcrDossier
    {
        $owner = $this->requireOwner($user);
        [$ownerType, $ownerId] = $this->ownerColumns($owner);

        $title = is_string($attributes['title'] ?? null) ? trim($attributes['title']) : '';
        if ($title === '') {
            throw new OcrException('Dossier title is required.', 'invalid_dossier', 422);
        }

        $dossier = new OcrDossier([
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'title' => $title,
            'metadata' => is_array($attributes['metadata'] ?? null) ? $this->stringKeyedArray($attributes['metadata']) : null,
        ]);
        $dossier->save();

        return $dossier;
    }

    public function show(string $dossierId, ?Authenticatable $user = null): OcrDossier
    {
        $dossier = $this->findOwned($dossierId, $user);
        $dossier->loadMissing('documents');

        return $dossier;
    }

    public function attachDocument(string $dossierId, string $documentId, ?Authenticatable $user = null): OcrDocument
    {
        $owner = $this->requireOwner($user);
        $dossier = $this->findOwned($dossierId, $user);

        if (! Str::isUuid($documentId)) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.document_not_found'),
                errorCode: 'document_not_found',
                httpStatus: 404,
            );
        }

        $docQuery = OcrDocument::query()->whereKey($documentId);
        [$ownerType, $ownerId] = $this->ownerColumns($owner);
        if ($ownerType !== null && $ownerId !== null) {
            $docQuery->where('owner_type', $ownerType)->where('owner_id', $ownerId);
        } else {
            $docQuery->whereNull('owner_type')->whereNull('owner_id');
        }

        $document = $docQuery->first();
        if (! $document instanceof OcrDocument) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.document_not_found'),
                errorCode: 'document_not_found',
                httpStatus: 404,
            );
        }

        $document->dossier_id = $dossier->id;
        $document->save();

        return $document;
    }

    public function destroy(string $dossierId, ?Authenticatable $user = null): void
    {
        $dossier = $this->findOwned($dossierId, $user);
        $dossier->delete();
    }

    private function findOwned(string $dossierId, ?Authenticatable $user): OcrDossier
    {
        $owner = $this->requireOwner($user);

        if (! Str::isUuid($dossierId)) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.dossier_not_found'),
                errorCode: 'dossier_not_found',
                httpStatus: 404,
            );
        }

        $dossier = $this->scopedQuery($owner)->whereKey($dossierId)->first();
        if (! $dossier instanceof OcrDossier) {
            throw new OcrException(
                message: (string) __('anagnosis::ocr.errors.dossier_not_found'),
                errorCode: 'dossier_not_found',
                httpStatus: 404,
            );
        }

        return $dossier;
    }

    /**
     * @return Builder<OcrDossier>
     */
    private function scopedQuery(?Model $owner): Builder
    {
        $query = OcrDossier::query();
        [$ownerType, $ownerId] = $this->ownerColumns($owner);

        if ($ownerType !== null && $ownerId !== null) {
            $query->where('owner_type', $ownerType)->where('owner_id', $ownerId);
        } else {
            $query->whereNull('owner_type')->whereNull('owner_id');
        }

        return $query;
    }

    private function requireOwner(?Authenticatable $user): ?Model
    {
        if ($user === null) {
            return null;
        }

        $resolver = config('ocr.templates.owner_resolver');
        if ((bool) config('ocr.templates.multi_tenant', false) && is_callable($resolver)) {
            $resolved = $resolver($user);
            if (! $resolved instanceof Model) {
                throw new OcrException((string) __('anagnosis::ocr.errors.forbidden'), 'forbidden', 403);
            }

            return $resolved;
        }

        if (! $user instanceof Model) {
            throw new OcrException((string) __('anagnosis::ocr.errors.forbidden'), 'forbidden', 403);
        }

        return $user;
    }

    /**
     * @return array{0: ?string, 1: string|int|null}
     */
    private function ownerColumns(?Model $owner): array
    {
        if ($owner === null) {
            return [null, null];
        }

        $key = $owner->getKey();
        if (! is_string($key) && ! is_int($key)) {
            return [null, null];
        }

        return [$owner->getMorphClass(), $key];
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>
     */
    private function stringKeyedArray(array $input): array
    {
        $result = [];
        foreach ($input as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
