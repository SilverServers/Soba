<?php

declare(strict_types=1);

namespace Cms\ContentType;

use Cms\Models\FieldGroup;

/**
 * Content Type schema resolver — the single answer to "what fields does this
 * Content Type actually have?"
 *
 * A Content Type's field list comes from two places that have to be merged:
 *
 *   1. Code-registered fields — the `fields` array passed to Registry::register()
 *      in config/content-types.php.
 *   2. Active DB field groups — created through the admin UI, or auto-created
 *      from an archetype, and stored in the `field_groups` table.
 *   3. For a type registered in code, its archetypes' own fields
 *      (`codeFields()`), which a type made on the Content Types screen has in
 *      its field groups already.
 *
 * Code-registered fields win on key collision, because code is the source of
 * truth for a developer-defined install.
 *
 * This merge used to live inline in Admin\ContentTypeController::__construct().
 * It was lifted here because more than one caller needs the resolved list — the
 * admin edit screen, and anything that has to reason about a Content Type's shape
 * programmatically (the API layer, and the CMS Assistant). Two copies
 * of this logic would eventually disagree about what fields a Content Type has,
 * which is the worst possible bug in anything that edits content.
 */
class ContentTypeSchema
{
    /** @var array<string, list<string>> what each type leaves out, once asked (`leftOut()`) */
    private static array $leftOut = [];

    /**
     * Resolve a Content Type definition with its full, merged field list.
     *
     * Returns null if the key is not registered — callers decide whether that is
     * a 404, an exception, or an empty result.
     *
     * Archetype-sourced fields are tagged with `_from_archetype` and
     * `_archetype_key` so the edit template can render them in their own cards.
     *
     * @return array<string, mixed>|null The Registry definition with 'fields' merged
     */
    public static function resolve(string $contentTypeKey): ?array
    {
        $contentType = Registry::get($contentTypeKey);
        if ($contentType === null) {
            return null;
        }

        $groups = FieldGroup::getActiveGroupsForContentType($contentTypeKey);
        $fields = self::mergeFields(self::codeFields($contentType, $groups), $groups);

        // WHAT AN ARCHETYPE LEAVES OUT of one it brings (`ArchetypeDefaults::
        // LEAVES_OUT`): an item rented by the day has no price or stock field.
        $out = ArchetypeDefaults::leftOut((array) ($contentType['archetypes'] ?? []));
        $contentType['fields'] = $out === [] ? $fields
            : array_values(array_filter($fields, static fn (array $f): bool => !in_array((string) ($f['key'] ?? ''), $out, true)));

        return $contentType;
    }

    /**
     * The fields a type brings before its field groups: what it was registered
     * with, and, for a type registered in code, its archetypes' own.
     *
     * A TYPE REGISTERED IN CODE GETS ITS ARCHETYPES' FIELDS, as a type made on
     * the Content Types screen does. That screen makes them as the archetype's
     * own field group (`ContentTypeDefinitionController::applyArchetype()`),
     * and a type registered in code never passes through it, so an event
     * registered in code had no start or end to type, and a product no price.
     *
     * Each archetype's fields (`ArchetypeDefaults::getFields()`), after the
     * type's own and tagged as that screen's group is, so the editor cards
     * them under the archetype's own heading and mark. A field the type
     * declares itself under one of their keys is used in that one's place, in
     * its card; one of the site's field groups that has the key keeps it in
     * that group. Either way a site that declared an archetype's fields itself
     * keeps its own definitions, and its entries keep their values. A type
     * made on the screen is returned as it was registered.
     *
     * A FIELD OF ITS OWN UNDER ANOTHER KEY can stand for one of them: the type
     * names it (`'archetype_keys' => ['rental_rate_day' => 'rate_daily']`), and
     * it is used in that one's place, so a type that kept an archetype's facts
     * in fields of its own takes the archetype with its entries' values where
     * they are. Named but not declared, the archetype's field is drawn under
     * the type's key (`Registry::fieldKey()` is the one reader of the names).
     * Either way it carries the archetype's key as `_stands_for`, so its box
     * is drawn as the archetype's is (`Commerce\Product::pricePlaces()`).
     *
     * AN ARCHETYPE'S FIELD THE TYPE HAS NO USE FOR is not brought: the type
     * names it (`'without' => ['product_sku']`, `Registry::without()`), and
     * its editor shows the archetype's card without it. A field the type
     * declares itself, or one of the site's field groups holds, is drawn
     * whatever the type leaves out.
     *
     * @param array<string, mixed>             $contentType the Registry definition
     * @param array<int, array<string, mixed>> $groups      its active field groups
     * @return list<array<string, mixed>>
     */
    public static function codeFields(array $contentType, array $groups): array
    {
        $own = array_values((array) ($contentType['fields'] ?? []));
        if (($contentType['source'] ?? 'code') !== 'code') {
            return $own;
        }

        $ownByKey = [];
        foreach ($own as $field) {
            $ownByKey[(string) ($field['key'] ?? '')] ??= $field;
        }
        $named = array_filter((array) ($contentType['archetype_keys'] ?? []), 'is_string');
        $inGroups = [];
        foreach ($groups as $group) {
            array_push($inGroups, ...array_column((array) ($group['fields'] ?? []), 'key'));
        }

        $without = Registry::without((string) ($contentType['key'] ?? ''));

        $brought = [];
        $placed  = [];
        foreach ((array) ($contentType['archetypes'] ?? []) as $archetype) {
            foreach (ArchetypeDefaults::getFields((string) $archetype) as $field) {
                $key = (string) ($named[(string) $field['key']] ?? $field['key']);
                if (isset($placed[$key]) || in_array($key, $inGroups, true)) {
                    continue;
                }
                if (in_array((string) $field['key'], $without, true)) {
                    continue;
                }
                $stands = (string) $field['key'];
                $field = $ownByKey[$key] ?? (['key' => $key] + $field);
                $field['_from_archetype'] = true;
                $field['_stands_for']     = $stands;
                $field['_archetype_key']  = (string) $archetype;
                $field['_group_title']    = ArchetypeDefaults::getGroupTitle((string) $archetype);
                $brought[]    = $field;
                $placed[$key] = true;
            }
        }

        $rest = array_values(array_filter($own, static fn (array $f): bool => !isset($placed[(string) ($f['key'] ?? '')])));

        return array_merge($rest, $brought);
    }

    /**
     * The archetype fields a type leaves out, by their keys: the ones its
     * registration names (`Registry::without()`), or for a type made on the
     * Content Types screen every field of an archetype whose group it has,
     * less any that one of the site's field groups holds for the type, which
     * is the site's own field and is drawn, saved and read. The field groups
     * are asked for only where there is something to leave out, and once.
     *
     * @return list<string>
     */
    public static function leftOut(string $contentTypeKey): array
    {
        $named = Registry::without($contentTypeKey);
        $type  = Registry::get($contentTypeKey);
        $made  = $type !== null && ($type['source'] ?? 'code') !== 'code';
        if ($named === [] && !$made) {
            return [];
        }
        if (!isset(self::$leftOut[$contentTypeKey])) {
            // A TYPE MADE ON THE CONTENT TYPES SCREEN keeps each archetype's
            // fields in that archetype's field group, and leaves one out by
            // taking it from the group (`FieldGroup::keepChosen()`): of an
            // archetype that has its group, a field none of the type's groups
            // holds is left out as a registration's `'without'` leaves it.
            if ($made) {
                foreach ((array) ($type['archetypes'] ?? []) as $archetype) {
                    $group = FieldGroup::findArchetypeGroup($contentTypeKey, (string) $archetype);
                    if ($group !== null) {
                        array_push($named, ...array_column(ArchetypeDefaults::getFields((string) $archetype), 'key'));
                    }
                }
            }
            $held = [];
            foreach (FieldGroup::getActiveGroupsForContentType($contentTypeKey) as $group) {
                array_push($held, ...array_column((array) ($group['fields'] ?? []), 'key'));
            }
            self::$leftOut[$contentTypeKey] = array_values(array_diff($named, $held));
        }

        return self::$leftOut[$contentTypeKey];
    }

    /**
     * An entry's stored values as its type has them: a field the type leaves
     * out (`leftOut()`) is read as never set, so its default stands whatever
     * the entry kept from before the type left it out. A product's price,
     * delivery and stock (`Commerce\Product::fromPost()`, `Commerce\Stock`),
     * an entry's page and its card read them through this.
     *
     * @param  array<string, mixed> $meta the entry's values by key
     * @return array<string, mixed>
     */
    public static function kept(string $contentTypeKey, array $meta): array
    {
        $out = self::leftOut($contentTypeKey);

        return $out === [] ? $meta : array_diff_key($meta, array_flip($out));
    }

    /**
     * Just the merged field list, without the surrounding definition.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function fields(string $contentTypeKey): array
    {
        return self::resolve($contentTypeKey)['fields'] ?? [];
    }

    /**
     * Look up one field definition by its key. Null if the Content Type does not
     * define it — which is the check to make before writing a meta value, since
     * post_meta will happily store any key you hand it.
     *
     * @return array<string, mixed>|null
     */
    public static function field(string $contentTypeKey, string $fieldKey): ?array
    {
        foreach (self::fields($contentTypeKey) as $field) {
            if (($field['key'] ?? null) === $fieldKey) {
                return $field;
            }
        }
        return null;
    }

    /**
     * Merge code-registered fields with DB field group fields: a content
     * type's, and a settings page's (`Site\SettingsPages`), by one rule.
     *
     * @param array<int, array<string, mixed>> $codeFields Fields from Registry::register()
     * @param array<int, array<string, mixed>> $dbGroups   Rows from FieldGroup::getActiveGroupsForContentType()
     * @return array<int, array<string, mixed>>
     */
    public static function mergeFields(array $codeFields, array $dbGroups): array
    {
        $merged   = $codeFields;
        $seenKeys = array_column($codeFields, 'key');

        foreach ($dbGroups as $group) {
            $groupFields = $group['fields'];

            // WHICH GROUP A FIELD CAME FROM, on the field.
            //
            // The merge flattens every group into one list, which is right for a
            // consumer asking "what fields does this type have" and wrong for the
            // entry form, which has to head each group with the group's NAME. The
            // field group editor says, in its own help text, that the name
            // "appears as the heading above these fields on the entry form" — and
            // that was false: the form headed every custom field with
            // "<Type> details" and the group's name appeared nowhere. A form
            // telling its author what a value does, wrongly, is the same defect
            // as a control that posts nowhere.
            //
            // Underscore-prefixed, like the archetype tags below, because these
            // are facts ABOUT a field rather than part of its definition — nothing
            // in FieldRenderer's match reads them.
            foreach ($groupFields as &$g) {
                $g['_group_id']    = (int) $group['id'];
                $g['_group_title'] = (string) $group['title'];
                // Where its fields go on the entry editor (migration 149); '' follows the type.
                $g['_group_position'] = (string) ($group['position'] ?? '');
            }
            unset($g);

            // Tag archetype group fields so the edit template can card them separately.
            if (!empty($group['is_archetype'])) {
                foreach ($groupFields as &$f) {
                    $f['_from_archetype'] = true;
                    $f['_archetype_key']  = $group['archetype_key'] ?? '';
                }
                unset($f);
            }

            // Deduplicate: a code-registered field with the same key wins.
            foreach ($groupFields as $gf) {
                if (!in_array($gf['key'], $seenKeys, true)) {
                    $merged[]   = $gf;
                    $seenKeys[] = $gf['key'];
                }
            }
        }

        return $merged;
    }
}
