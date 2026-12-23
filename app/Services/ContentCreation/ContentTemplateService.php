<?php

namespace App\Services\ContentCreation;

use App\Models\ContentTemplate;
use App\Models\User;
use App\Models\VJ;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ContentTemplateService
{
    /**
     * Searchable picker options. With a VJ: that VJ's usable templates.
     * Without: templates whose VJ or name matches the search.
     *
     * @return array<string, string> key => label
     */
    public function optionsFor(string $kind, ?int $vjId = null, ?string $search = null, int $limit = 50): array
    {
        $search = trim((string) $search);
        $vjs = VJ::query()
            ->when($vjId, fn ($query) => $query->whereKey($vjId))
            ->when(! $vjId && $search !== '', function ($query) use ($search, $kind): void {
                $query->where(function ($query) use ($search, $kind): void {
                    $query->where('name', 'like', '%'.$search.'%')
                        ->orWhereHas('contentTemplates', fn ($templates) => $templates->active()->forKind($kind)
                            ->where('name', 'like', '%'.$search.'%'));
                });
            })
            ->orderBy('name')
            ->limit($limit)
            ->get(['id', 'name']);

        if ($vjs->isEmpty()) {
            return [];
        }

        $templates = ContentTemplate::query()
            ->active()
            ->forKind($kind)
            ->whereIn('vj_id', $vjs->modelKeys())
            ->orderBy('name')
            ->get()
            ->groupBy('vj_id');

        $options = [];
        foreach ($vjs as $vj) {
            $rows = $templates->get($vj->id, new Collection);
            $default = $this->effectiveDefault((int) $vj->id, $kind, $vj, $rows);
            if ($default->isComputed()) {
                $options[$default->key] = $default->label();
            }
            foreach ($rows as $row) {
                $label = $vj->name.' / '.$row->name.($default->templateId === $row->id ? ' (default)' : '');
                if ($search !== '' && ! $vjId && ! Str::contains(Str::lower($label), Str::lower($search))) {
                    continue;
                }
                $options['tpl:'.$row->id] = $label;
            }
        }

        return array_slice($options, 0, $limit, true);
    }

    public function labelFor(?string $key, string $kind): ?string
    {
        return $this->resolve($key, $kind)?->label();
    }

    /**
     * Resolve a template key for a media kind. Archived templates, templates
     * for an incompatible kind and unknown VJs resolve to null.
     */
    public function resolve(?string $key, string $kind): ?ResolvedTemplate
    {
        $key = trim((string) $key);
        if (preg_match('/^tpl:(\d+)$/', $key, $match)) {
            $template = ContentTemplate::query()->with('vj:id,name')->find((int) $match[1]);
            if (! $template || $template->isArchived() || ! $template->supportsKind($kind) || ! $template->vj) {
                return null;
            }
            $default = $this->effectiveDefault((int) $template->vj_id, $kind);

            return $this->fromModel($template, $kind, $default->templateId === $template->id);
        }

        if (preg_match('/^std:(\d+)$/', $key, $match)) {
            $vj = VJ::query()->find((int) $match[1], ['id', 'name']);
            if (! $vj) {
                return null;
            }
            $saved = $this->savedStandard((int) $vj->id, $kind);
            if ($saved) {
                $default = $this->effectiveDefault((int) $vj->id, $kind);

                return $this->fromModel($saved, $kind, $default->templateId === $saved->id);
            }

            return $this->computedStandard($vj, $kind, $this->effectiveDefault((int) $vj->id, $kind)->isComputed());
        }

        return null;
    }

    /**
     * One deterministic effective default per VJ and media kind: a default
     * scoped exactly to the kind beats a "both" default; ties break on the
     * most recent default change, then the highest id. Without a saved
     * default, a saved "Standard" applies, otherwise the computed Standard.
     */
    public function effectiveDefault(int $vjId, string $kind, ?VJ $vj = null, ?Collection $activeTemplates = null): ResolvedTemplate
    {
        $vj ??= VJ::query()->find($vjId, ['id', 'name']);
        $exact = ContentTemplate::kindScope($kind);
        $rows = ($activeTemplates ?? ContentTemplate::query()->active()->forKind($kind)->where('vj_id', $vjId)->get())
            ->filter(fn (ContentTemplate $row): bool => ! $row->isArchived() && $row->supportsKind($kind));

        $defaults = $rows->filter(fn (ContentTemplate $row): bool => (bool) $row->is_default)
            ->sort(fn (ContentTemplate $a, ContentTemplate $b): int => [
                $b->scope === $exact, $b->default_set_at?->getTimestamp() ?? 0, $b->id,
            ] <=> [
                $a->scope === $exact, $a->default_set_at?->getTimestamp() ?? 0, $a->id,
            ]);

        if ($chosen = $defaults->first()) {
            return $this->fromModel($chosen->setRelation('vj', $vj), $kind, true);
        }

        $standard = $rows->filter(fn (ContentTemplate $row): bool => Str::lower($row->name) === Str::lower(TemplateSettings::STANDARD_NAME))
            ->sortByDesc(fn (ContentTemplate $row): array => [$row->scope === $exact, $row->id])
            ->first();
        if ($standard) {
            return $this->fromModel($standard->setRelation('vj', $vj), $kind, true);
        }

        return $this->computedStandard($vj ?? new VJ(['name' => 'VJ #'.$vjId]), $kind, true, $vjId);
    }

    /**
     * Create or update a template from allowlisted settings. Saving never
     * creates content, dispatches a job or sends a notification.
     *
     * @param  array{vj_id: int, name: string, scope: string, settings: array<string, mixed>, is_default?: bool}  $data
     */
    public function save(array $data, User $actor, ?ContentTemplate $existing = null): ContentTemplate
    {
        Gate::forUser($actor)->authorize($existing ? 'update' : 'create', $existing ?? ContentTemplate::class);

        $validated = validator($data, [
            'vj_id' => ['required', 'integer', Rule::exists('vjs', 'id')],
            'name' => ['required', 'string', 'max:120'],
            'scope' => ['required', Rule::in(array_keys(ContentTemplate::SCOPES))],
            'settings' => ['present', 'array'],
            'is_default' => ['sometimes', 'boolean'],
        ])->validate();
        $name = trim(preg_replace('/\s+/', ' ', $validated['name']));

        $kindForValidation = $validated['scope'] === ContentTemplate::SCOPE_MOVIE ? 'movie' : 'tv';
        $settings = TemplateSettings::validate($validated['settings'], $kindForValidation);

        return DB::transaction(function () use ($validated, $name, $settings, $actor, $existing): ContentTemplate {
            // Serialise template changes per VJ so name and default checks
            // cannot race with a concurrent save.
            VJ::query()->whereKey($validated['vj_id'])->lockForUpdate()->first();

            $clash = ContentTemplate::query()->active()
                ->where('vj_id', $validated['vj_id'])
                ->where('name', $name)
                ->when($existing, fn ($query) => $query->whereKeyNot($existing->id))
                ->exists();
            if ($clash) {
                throw ValidationException::withMessages(['name' => 'This VJ already has an active template named "'.$name.'".']);
            }

            $template = $existing ?? new ContentTemplate;
            $template->fill([
                'vj_id' => (int) $validated['vj_id'],
                'name' => $name,
                'scope' => $validated['scope'],
                'settings' => $settings,
            ]);
            if (! $existing) {
                $template->created_by = $actor->id;
            }
            $template->updated_by = $actor->id;
            $template->save();

            if (($validated['is_default'] ?? false) === true) {
                $this->markDefault($template);
            } elseif (array_key_exists('is_default', $validated) && $template->is_default) {
                $template->forceFill(['is_default' => false])->save();
            }

            return $template->fresh();
        });
    }

    public function setDefault(ContentTemplate $template, User $actor): ContentTemplate
    {
        Gate::forUser($actor)->authorize('update', $template);
        if ($template->isArchived()) {
            throw ValidationException::withMessages(['template' => 'Restore this template before making it the default.']);
        }

        return DB::transaction(function () use ($template, $actor): ContentTemplate {
            VJ::query()->whereKey($template->vj_id)->lockForUpdate()->first();
            $template->forceFill(['updated_by' => $actor->id])->save();
            $this->markDefault($template);

            return $template->fresh();
        });
    }

    public function archive(ContentTemplate $template, User $actor): ContentTemplate
    {
        Gate::forUser($actor)->authorize('update', $template);
        $template->forceFill(['archived_at' => now(), 'is_default' => false, 'updated_by' => $actor->id])->save();

        return $template->fresh();
    }

    public function restore(ContentTemplate $template, User $actor): ContentTemplate
    {
        Gate::forUser($actor)->authorize('update', $template);

        return DB::transaction(function () use ($template, $actor): ContentTemplate {
            VJ::query()->whereKey($template->vj_id)->lockForUpdate()->first();
            if (ContentTemplate::query()->active()->where('vj_id', $template->vj_id)->where('name', $template->name)->exists()) {
                throw ValidationException::withMessages(['name' => 'Rename the active template called "'.$template->name.'" before restoring this one.']);
            }
            $template->forceFill(['archived_at' => null, 'updated_by' => $actor->id])->save();

            return $template->fresh();
        });
    }

    public function duplicate(ContentTemplate $template, User $actor): ContentTemplate
    {
        Gate::forUser($actor)->authorize('create', ContentTemplate::class);
        $name = $template->name.' (copy)';
        $n = 2;
        while (ContentTemplate::query()->active()->where('vj_id', $template->vj_id)->where('name', $name)->exists()) {
            $name = $template->name.' (copy '.$n++.')';
        }

        return $this->save([
            'vj_id' => (int) $template->vj_id,
            'name' => $name,
            'scope' => $template->scope,
            'settings' => (array) $template->settings,
            'is_default' => false,
        ], $actor);
    }

    /** Caller holds the VJ lock. */
    private function markDefault(ContentTemplate $template): void
    {
        $overlapping = $template->scope === ContentTemplate::SCOPE_BOTH
            ? array_keys(ContentTemplate::SCOPES)
            : [$template->scope];

        ContentTemplate::query()
            ->where('vj_id', $template->vj_id)
            ->whereKeyNot($template->id)
            ->whereIn('scope', $overlapping)
            ->where('is_default', true)
            ->update(['is_default' => false]);

        $template->forceFill(['is_default' => true, 'default_set_at' => now()])->save();
    }

    private function savedStandard(int $vjId, string $kind): ?ContentTemplate
    {
        return ContentTemplate::query()->active()->forKind($kind)
            ->where('vj_id', $vjId)
            ->where('name', TemplateSettings::STANDARD_NAME)
            ->orderByRaw('scope = ? desc', [ContentTemplate::kindScope($kind)])
            ->orderByDesc('id')
            ->first();
    }

    private function fromModel(ContentTemplate $template, string $kind, bool $isDefault): ResolvedTemplate
    {
        $stored = array_intersect_key((array) $template->settings, array_flip(TemplateSettings::keys($kind)));
        if (array_key_exists('category_id', $stored) && $stored['category_id'] === null) {
            unset($stored['category_id']);
        }

        return new ResolvedTemplate(
            key: 'tpl:'.$template->id,
            vjId: (int) $template->vj_id,
            vjName: (string) ($template->vj?->name ?? 'VJ #'.$template->vj_id),
            name: (string) $template->name,
            scope: (string) $template->scope,
            settings: TitleAccessRules::enforce(array_merge(TemplateSettings::base($kind), $stored)),
            templateId: (int) $template->id,
            isDefault: $isDefault,
        );
    }

    private function computedStandard(VJ $vj, string $kind, bool $isDefault, ?int $vjId = null): ResolvedTemplate
    {
        $id = (int) ($vj->id ?? $vjId);

        return new ResolvedTemplate(
            key: 'std:'.$id,
            vjId: $id,
            vjName: (string) $vj->name,
            name: TemplateSettings::STANDARD_NAME,
            scope: ContentTemplate::SCOPE_BOTH,
            settings: TemplateSettings::base($kind),
            templateId: null,
            isDefault: $isDefault,
        );
    }
}
