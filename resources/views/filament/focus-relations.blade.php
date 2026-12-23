<span x-data x-init="if (new URL(location.href).searchParams.has('focusRelations')) {
    $nextTick(() => $el.closest('.fi-page')?.querySelector('.fi-resource-relation-managers')?.scrollIntoView({block: 'start'}))
}"></span>
