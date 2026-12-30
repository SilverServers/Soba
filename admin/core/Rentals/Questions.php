<?php

declare(strict_types=1);

namespace Cms\Rentals;

use Cms\Bookings\Questions as BookingQuestions;
use Cms\ContentType\ContentTypeSchema;
use Cms\ContentType\Registry;
use Cms\Models\FieldGroup;
use Cms\Site\Words;

/**
 * WHAT A RENTAL ASKS THE RENTER: the site's own questions for its agreement
 * (rented for a business or not, the business's name, the person acting for
 * it), a field group placed on the rentals of a type (`rentals:{type}`,
 * ticked in Structure → Field groups, as a booking's are: `Bookings\Questions`).
 * Asked once per rental at the checkout and by a staff rental, drawn, read and
 * checked as a booking's are (`Bookings\BookForm`), a question with a rule shown
 * only when its rule holds, and kept on the rental as answered
 * (`rentals.answers`), each answer under its question's label as well as its
 * key, so a question renamed or taken away later leaves what was asked.
 *
 * The kinds asked are a booking's (`Bookings\Questions::KINDS`); a field of any
 * other kind in the group is never asked.
 */
final class Questions
{
    /** How a field group's location names the rentals of a type: `rentals:equipment`. */
    public const LOCATION = 'rentals:';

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
     * The questions the rentals of these types ask, in each type's groups'
     * order, a question asked once however many of the types ask it.
     *
     * @param list<string> $types
     * @return list<array<string, mixed>>
     */
    public static function fields(array $types): array
    {
        $out = [];
        foreach (array_values(array_unique($types)) as $type) {
            if (Registry::get($type) === null || !Item::isType($type)) {
                continue;
            }
            $merged = ContentTypeSchema::mergeFields([], FieldGroup::getActiveGroupsForContentType(self::location($type)));
            foreach ($merged as $field) {
                $key = (string) ($field['key'] ?? '');
                if ($key !== '' && !isset($out[$key]) && in_array((string) ($field['type'] ?? ''), BookingQuestions::KINDS, true)) {
                    $out[$key] = $field;
                }
            }
        }

        return array_values($out);
    }

    /**
     * The types of the rental lines in a basket (`Cart::items()`).
     *
     * @param list<array<string, mixed>> $items
     * @return list<string>
     */
    public static function typesIn(array $items): array
    {
        $types = [];
        foreach ($items as $line) {
            if (isset($line['rental'])) {
                $types[] = (string) $line['product']['post_type'];
            }
        }

        return array_values(array_unique($types));
    }

    /**
     * The types of these entries: the items a staff rental is for.
     *
     * @param list<int> $postIds
     * @return list<string>
     */
    public static function typesOf(array $postIds): array
    {
        $postIds = array_values(array_unique(array_filter(array_map('intval', $postIds), static fn (int $id): bool => $id > 0)));
        if ($postIds === []) {
            return [];
        }
        $stmt = \Cms\Database\Database::getInstance()->prepare('SELECT DISTINCT post_type FROM posts WHERE id IN (' . implode(',', array_fill(0, count($postIds), '?')) . ')');
        $stmt->execute($postIds);

        return array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * A rental's answers as kept, each its question's key, label and value, in the order asked.
     *
     * @param array<string, mixed> $rental a `rentals` row
     * @return list<array{key: string, label: string, value: string}>
     */
    public static function answered(array $rental): array
    {
        $kept = json_decode((string) ($rental['answers'] ?? ''), true);
        $out  = [];
        foreach (is_array($kept) ? $kept : [] as $key => $answer) {
            if (is_array($answer) && trim((string) ($answer['value'] ?? '')) !== '') {
                $out[] = ['key' => (string) $key, 'label' => (string) ($answer['label'] ?? $key), 'value' => (string) $answer['value']];
            }
        }

        return $out;
    }

    /**
     * WHAT A RENTAL'S AGREEMENT NEEDS, AS KEPT: the renter's street address,
     * the pickup's time, where it will be used, then each answer, each a key,
     * a label and its value, those not asked left out. What the rental's
     * screen, its day sheet, its emails, its page, its confirmation and the
     * head of its signed copies show; without the time where a sentence says
     * it already (`RentalMail::nextSteps()`).
     *
     * @param array<string, mixed> $rental a `rentals` row
     * @return list<array{key: string, label: string, value: string}>
     */
    public static function details(array $rental, bool $withTime = true): array
    {
        $out = [];
        if (trim((string) ($rental['address'] ?? '')) !== '') {
            $out[] = ['key' => 'address', 'label' => Words::label('rental_street'), 'value' => trim((string) $rental['address'])];
        }
        if ($withTime && (string) ($rental['pickup_time'] ?? '') !== '') {
            $out[] = ['key' => 'pickup_time', 'label' => Words::label('rental_pickup_time'), 'value' => Availability::timeName((string) $rental['pickup_time'])];
        }
        if (trim((string) ($rental['jobsite'] ?? '')) !== '') {
            $out[] = ['key' => 'jobsite', 'label' => Words::label('rental_jobsite'), 'value' => trim((string) $rental['jobsite'])];
        }
        foreach (self::answered($rental) as $answer) {
            $out[] = ['key' => 'answer:' . $answer['key'], 'label' => $answer['label'], 'value' => $answer['value']];
        }

        return $out;
    }

    /**
     * The same as lines of plain text, `Label: value`, a value of several lines
     * on one, for an email.
     *
     * @param list<array{key: string, label: string, value: string}> $details
     */
    public static function text(array $details): string
    {
        return implode("\n", array_map(static fn (array $d): string => $d['label'] . ': ' . preg_replace('/\s*\n\s*/', ', ', $d['value']), $details));
    }
}
