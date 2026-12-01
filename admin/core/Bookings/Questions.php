<?php

declare(strict_types=1);

namespace Cms\Bookings;

use Cms\ContentType\ContentTypeSchema;
use Cms\ContentType\Registry;
use Cms\Models\FieldGroup;

/**
 * WHAT A BOOKING ASKS THE PARTY: an offering's own questions, a field group
 * placed on the bookings of its type (`bookings:{type}`, ticked in Structure →
 * Field groups, as a taxonomy's terms are a place: `ContentType\TermFields`).
 * Asked on the Book form and kept on the booking as it was answered
 * (`bookings.answers`), each answer under its question's label as well as its
 * key, so a question renamed or taken away later leaves what was asked.
 *
 * ── THE KINDS A PARTY CAN ANSWER ON A PAGE ──────────────────────────────────
 * Text, a paragraph, a number, an email, a telephone, a date, a choice from a
 * list, and a tick box. A field of any other kind in the group (a picture, a
 * repeater) is a thing staff fill in, never asked.
 */
final class Questions
{
    /** How a field group's location names the bookings of a type: `bookings:tours`. */
    public const LOCATION = 'bookings:';

    /** The field kinds asked on the Book form. */
    public const KINDS = ['text', 'textarea', 'number', 'phone', 'email', 'date', 'select', 'checkbox'];

    public static function location(string $type): string
    {
        return self::LOCATION . $type;
    }

    /** The type a field group's location names, or null when it names something else. */
    public static function fromLocation(string $location): ?string
    {
        return str_starts_with($location, self::LOCATION) ? substr($location, strlen(self::LOCATION)) : null;
    }

    /**
     * The questions the bookings of a type ask, in their groups' order.
     *
     * @return list<array<string, mixed>>
     */
    public static function fields(string $type): array
    {
        if (Registry::get($type) === null || !Offering::isType($type)) {
            return [];
        }
        $merged = ContentTypeSchema::mergeFields([], FieldGroup::getActiveGroupsForContentType(self::location($type)));

        return array_values(array_filter($merged, static fn (array $f): bool => in_array((string) ($f['type'] ?? ''), self::KINDS, true)));
    }
}
