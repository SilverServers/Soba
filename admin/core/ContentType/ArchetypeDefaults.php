<?php

declare(strict_types=1);

namespace Cms\ContentType;

/**
 * ArchetypeDefaults — provides default field groups, supports, and icons
 * for each content archetype (Post, Event, Listing, Product, Announcement).
 *
 * When a Content Type is created via the admin UI and an archetype is selected,
 * the default fields are copied into a real DB field group. The user can then
 * freely edit or delete individual fields — archetypes are a starting point.
 */
class ArchetypeDefaults
{
    /**
     * EVERY ARCHETYPE, in the order the Content Types screen offers them: the
     * one list its form draws and its controller accepts.
     */
    public const KEYS = ['post', 'event', 'listing', 'product', 'bookable', 'rentable', 'announcement', 'course', 'module', 'lesson'];

    /**
     * WHAT AN ARCHETYPE BRINGS WITH IT: a bookable offering is sold per
     * person, so it is a product too, its price the product's. An item rented
     * by the day is a product too, priced by its own rates (`Rentals\Item`).
     *
     * @var array<string, list<string>>
     */
    public const BRINGS = ['bookable' => ['product'], 'rentable' => ['product']];

    /**
     * WHAT AN ARCHETYPE LEAVES OUT of one it brings: an item rented by the day
     * has no price, sale or stock of its own (its rates price a span and its
     * units are counted on their own), and its delivery is asked for at the
     * checkout, so its editor offers none of those product fields.
     *
     * @var array<string, list<string>>
     */
    public const LEAVES_OUT = ['rentable' => ['product_price', 'product_sale_price', 'product_sale_from', 'product_sale_to',
        'product_needs_delivery', 'product_manage_stock', 'product_stock_qty', 'product_stock_status']];

    /**
     * WHAT A TYPE MADE WITH AN ARCHETYPE STARTS WITHOUT, on the Content Types
     * screen: a course is not posted and its places are not stock, so a type
     * made both a Course and a Product starts with the product's delivery and
     * stock fields unticked under Product, each the owner's to tick
     * (`type-form.js`). A type that exists keeps the fields it has.
     *
     * @var array<string, list<string>>
     */
    public const STARTS_WITHOUT = ['course' => ['product_needs_delivery', 'product_manage_stock', 'product_stock_qty', 'product_stock_status']];

    /**
     * The product fields the archetypes given leave out (`LEAVES_OUT`).
     *
     * @param  list<string> $archetypes
     * @return list<string>
     */
    public static function leftOut(array $archetypes): array
    {
        $out = [];
        foreach ($archetypes as $archetype) {
            array_push($out, ...(self::LEAVES_OUT[$archetype] ?? []));
        }

        return array_values(array_unique($out));
    }

    /**
     * The archetypes given, each once, and after them what they bring
     * (`BRINGS`) that is not among them.
     *
     * @param  list<string> $archetypes
     * @return list<string>
     */
    public static function withBrought(array $archetypes): array
    {
        $out = array_values(array_unique($archetypes));
        foreach ($out as $archetype) {
            foreach (self::BRINGS[$archetype] ?? [] as $brought) {
                if (!in_array($brought, $out, true)) {
                    $out[] = $brought;
                }
            }
        }

        return $out;
    }

    /**
     * AN ARCHETYPE THAT STANDS ALONE: an announcement has no page and is in no
     * list, so it is never also a post, an event, a listing or a product.
     */
    public const ALONE = ['announcement'];

    /**
     * Return the default fields for an archetype.
     * Returns an array of FieldRenderer-compatible field definitions.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getFields(string $archetype): array
    {
        return match ($archetype) {
            'event' => [
                [
                    'key'      => 'event_start_date',
                    // PLAIN TEXT, not pre-escaped. A label stored as `&amp;` is escaped
                    // AGAIN at output and renders literally as "Start Date &amp;amp;
                    // Time". Escaping belongs at the boundary (FieldRenderer, via
                    // View::escape), never in the data.
                    'label'    => 'Start Date & Time',
                    'type'     => 'datetime',
                    'required' => true,
                    // ── THE SHAPE COMES WITH THE SHAPE ──────────────────────
                    // With every generated field at `full`, a ticked archetype
                    // would produce four short values in four 700px boxes
                    // stacked down the form, laid out by accident rather than
                    // by intent, because nothing said otherwise.
                    //
                    // `width` is the field group's own Presentation setting,
                    // whitelisted in FieldGroup::saveFields() and read by
                    // FieldRenderer — so this is not a new mechanism, it is the
                    // existing one given a value. The author can change any of
                    // it afterwards on the group, which is the whole point of a
                    // starting shape.
                    //
                    // Start and End are a PAIR and sit side by side.
                    'width'    => 'half',
                ],
                [
                    'key'   => 'event_end_date',
                    'label' => 'End Date & Time',
                    'type'  => 'datetime',
                    'width' => 'half',
                ],
                [
                    'key'         => 'event_location',
                    'label'       => 'Location',
                    'type'        => 'text',
                    'placeholder' => 'e.g. Conference Room A',
                ],
                [
                    'key'         => 'event_url',
                    'label'       => 'Event URL',
                    'type'        => 'text',
                    'placeholder' => 'https://...',
                ],
            ],

            'listing' => [
                [
                    'key'         => 'listing_subtitle',
                    'label'       => 'Subtitle / Role',
                    'type'        => 'text',
                    'placeholder' => 'e.g. Lead Developer',
                ],
                [
                    'key'   => 'listing_email',
                    'label' => 'Email Address',
                    'type'  => 'text',
                    'width' => 'half',
                ],
                [
                    'key'   => 'listing_phone',
                    'label' => 'Phone Number',
                    'type'  => 'text',
                    'width' => 'half',
                ],
                [
                    'key'         => 'listing_website',
                    'label'       => 'Website',
                    'type'        => 'text',
                    'placeholder' => 'https://...',
                ],
            ],

            'product' => [
                [
                    'key'   => 'product_price',
                    'label' => 'Price',
                    'type'  => 'number',
                    'min'   => '0',
                    'width' => 'half',
                ],
                [
                    'key'   => 'product_sale_price',
                    'label' => 'Sale Price',
                    'type'  => 'number',
                    'min'   => '0',
                    'width' => 'half',
                ],
                [
                    // THE DAYS A SALE RUNS, both included, in the site's own
                    // days (`Product::saleOpen()`), under the sale price they
                    // belong to. Blank is open-ended, so a sale price with no
                    // dates is on until it is taken off. Migration 095 gives
                    // types made before this the same two, in the same place.
                    'key'   => 'product_sale_from',
                    'label' => 'Sale starts',
                    'type'  => 'date',
                    'width' => 'half',
                ],
                [
                    'key'   => 'product_sale_to',
                    'label' => 'Sale ends',
                    'type'  => 'date',
                    'width' => 'half',
                ],
                [
                    'key'   => 'product_sku',
                    'label' => 'SKU',
                    'type'  => 'text',
                    'width' => 'half',
                ],
                [
                    // DELIVERY IS OPT-IN FOR THE SAME REASON COUNTING IS. A
                    // membership, a ticket and a download are all sold here and
                    // none of them goes in a van; charging to deliver one is
                    // the kind of wrong that makes a customer close the tab.
                    //
                    // Off, `Commerce\Shipping` charges this basket nothing
                    // whatever the shop has configured — so an install that
                    // already exists cannot start charging delivery on its back
                    // catalogue the day a rate is set.
                    'key'   => 'product_needs_delivery',
                    'label' => 'Needs delivering',
                    'type'  => 'checkbox',
                    'width' => 'half',
                ],
                [
                    // COUNTING IS OPT-IN. A membership, a ticket to an
                    // unlimited event or a downloadable file never runs out,
                    // and forcing a number on them makes every owner type 999
                    // to mean "yes". Off, the status word below is the whole
                    // answer and `Commerce\Stock` does nothing at all.
                    'key'   => 'product_manage_stock',
                    'label' => 'Count stock',
                    'type'  => 'checkbox',
                    'width' => 'half',
                ],
                [
                    'key'   => 'product_stock_qty',
                    'label' => 'Units in stock',
                    'type'  => 'number',
                    'min'   => '0',
                    'width' => 'half',
                ],
                [
                    'key'     => 'product_stock_status',
                    'label'   => 'Stock Status',
                    'type'    => 'select',
                    'width'   => 'half',
                    'options' => [
                        'in_stock'     => 'In Stock',
                        'out_of_stock' => 'Out of Stock',
                        'on_backorder' => 'On Backorder',
                    ],
                ],
                [
                    // MORE PHOTOS than the featured one, in the owner's order:
                    // a repeater of images, the mechanism a field group already
                    // has, drawn on the product page as thumbnails under the
                    // main photo. A colour's own photo goes on its options.
                    'key'        => 'product_gallery',
                    'label'      => 'More photos',
                    'type'       => 'repeater',
                    'sub_fields' => [
                        ['key' => 'image', 'label' => 'Photo', 'type' => 'image'],
                    ],
                ],
            ],

            // ── AN OFFERING BOOKED AT ITS TIMES (`Bookings\*`) ────────────
            // How long it lasts, which with the schedule's times and the gap
            // after it says how long a group is out, and the most people one
            // group can be. Its price per person is the product's.
            'bookable' => [
                [
                    'key'          => 'booking_minutes',
                    'label'        => 'Minutes',
                    'type'         => 'number',
                    'required'     => true,
                    'min'          => '1',
                    'width'        => 'half',
                    'instructions' => 'How long it lasts, from its start.',
                ],
                [
                    'key'          => 'booking_most_people',
                    'label'        => 'Most people in a group',
                    'type'         => 'number',
                    'required'     => true,
                    'min'          => '1',
                    'width'        => 'half',
                ],
                // BOOKED BY REQUEST: the field is the switch. Blank, it is booked
                // at its times from the schedule; a number, it is asked for on a
                // day at least that many days ahead and a morning or afternoon,
                // and staff confirm each (`Bookings\Request`).
                [
                    'key'          => 'booking_request_days',
                    'label'        => 'Booked by request, days ahead',
                    'type'         => 'number',
                    'min'          => '0',
                    'width'        => 'half',
                    'instructions' => 'Blank: booked at its times. A number: asked for on a day at least that many days ahead, morning or afternoon, and confirmed by you.',
                ],
            ],

            // ── AN ITEM RENTED BY THE DAY (`Rentals\*`) ─────────────────────
            // Its three rates as the business types them, never worked out from
            // each other (`Rentals\Pricing`), its deposit for each unit, and how
            // it is booked: paid online, or reserved and paid in person. Blank
            // is paid online. Its units, each with its number and serial
            // number, are a card of their own on its editor (`Rentals\Units`),
            // never a field, so a serial number reaches nothing public.
            'rentable' => [
                [
                    'key'          => 'rental_rate_day',
                    'label'        => 'Day rate',
                    'type'         => 'number',
                    'required'     => true,
                    'min'          => '0',
                    'width'        => 'third',
                    'instructions' => 'What one day costs.',
                ],
                [
                    'key'          => 'rental_rate_week',
                    'label'        => 'Week rate',
                    'type'         => 'number',
                    'min'          => '0',
                    'width'        => 'third',
                    'instructions' => 'Seven days. Blank: priced by the day.',
                ],
                [
                    'key'          => 'rental_rate_month',
                    'label'        => 'Month rate',
                    'type'         => 'number',
                    'min'          => '0',
                    'width'        => 'third',
                    'instructions' => '28 days. Blank: priced by the week and the day.',
                ],
                // WHAT IS CHARGED AT RETURN beyond the days (`Rentals\Charges`):
                // the hours on its meter a day includes and what each hour
                // over costs, and what a day late costs. Each is typed, never
                // worked out from the rates; blank charges nothing for hours,
                // and a late day at the day rate.
                [
                    'key'          => 'rental_hours_included',
                    'label'        => 'Hours a day includes',
                    'type'         => 'number',
                    'min'          => '0',
                    'width'        => 'third',
                    'instructions' => 'On its hour meter, for each day rented. Blank: no limit.',
                ],
                [
                    'key'          => 'rental_rate_hour',
                    'label'        => 'Extra-hour rate',
                    'type'         => 'number',
                    'min'          => '0',
                    'width'        => 'third',
                    'instructions' => 'Each hour over what the days include.',
                ],
                [
                    'key'          => 'rental_rate_late',
                    'label'        => 'Late rate',
                    'type'         => 'number',
                    'min'          => '0',
                    'width'        => 'third',
                    'instructions' => 'Each day it comes back late. Blank: the day rate.',
                ],
                [
                    'key'          => 'rental_deposit',
                    'label'        => 'Deposit',
                    'type'         => 'number',
                    'min'          => '0',
                    'width'        => 'half',
                    'instructions' => 'For each unit rented, held or taken at pickup.',
                ],
                [
                    'key'     => 'rental_booking',
                    'label'   => 'How it is booked',
                    'type'    => 'select',
                    'width'   => 'half',
                    'options' => [
                        'online'  => 'Booked and paid online',
                        'reserve' => 'Reserved online, paid in person',
                    ],
                ],
                // WHAT IS READ AT THE HANDOVER, out and back, and printed on
                // the rental's agreement (`Rentals\Agreement`): ticked, staff
                // give each unit's reading at check-out and check-in.
                [
                    'key'          => 'rental_reads_hours',
                    'label'        => 'Has an hour meter',
                    'type'         => 'checkbox',
                    'width'        => 'half',
                    'instructions' => 'Its hours are read at check-out and check-in.',
                ],
                [
                    'key'          => 'rental_reads_fuel',
                    'label'        => 'Takes fuel',
                    'type'         => 'checkbox',
                    'width'        => 'half',
                    'instructions' => 'Its fuel level is read at check-out and check-in.',
                ],
            ],

            // AN ANNOUNCEMENT (`Site\Announcements`): how and where it shows.
            // Its title and message are the entry's own, and so are the dates
            // it runs between, its publish date and its unpublish date.
            'announcement' => [
                [
                    'key'      => 'announcement_placement',
                    'label'    => 'Shown as',
                    'type'     => 'select',
                    'required' => true,
                    'width'    => 'half',
                    'options'  => \Cms\Site\Announcements::PLACEMENTS,
                ],
                [
                    'key'      => 'announcement_tone',
                    'label'    => 'Tone',
                    'type'     => 'select',
                    'required' => true,
                    'width'    => 'half',
                    'options'  => \Cms\Site\Announcements::TONES,
                ],
                [
                    'key'          => 'announcement_slot',
                    'label'        => 'Slot',
                    'type'         => 'text',
                    'instructions' => 'The name the theme gives the place, such as sidebar.',
                    'logic'        => ['action' => 'show', 'match' => 'all',
                                       'rules' => [['field' => 'announcement_placement', 'op' => 'is', 'value' => 'slot']]],
                ],
                [
                    'key'          => 'announcement_link',
                    'label'        => 'Link',
                    'type'         => 'text',
                    'width'        => 'half',
                    'instructions' => 'A page of this site, such as /menu, or a full address. Its button goes there.',
                ],
                [
                    'key'          => 'announcement_button',
                    'label'        => 'Its button says',
                    'type'         => 'text',
                    'width'        => 'half',
                    'instructions' => 'Left blank, Read more (Settings → Site text).',
                    'logic'        => ['action' => 'show', 'match' => 'all',
                                       'rules' => [['field' => 'announcement_link', 'op' => 'not_empty', 'value' => '']]],
                ],
                [
                    'key'          => 'announcement_show_on',
                    'label'        => 'Shows on',
                    'type'         => 'textarea',
                    'rows'         => 3,
                    'instructions' => 'Left blank, every page. Or one address a line: / for the front page, /about for a page,'
                        . ' and an address ending in * for every page under it, such as /events/* for every event.',
                ],
                [
                    'key'          => 'announcement_never_on',
                    'label'        => 'Never on',
                    'type'         => 'textarea',
                    'rows'         => 3,
                    'instructions' => 'One address a line, written the same way. A page named here never shows it, even one Shows on names.',
                ],
            ],

            // ── A COURSE, ITS MODULES AND ITS LESSONS (`Content\Courses`) ──
            // A course is sold, so it is a product too: its price is the
            // product's. By arrangement, it is shown and never sold; staff give
            // each member access.
            'course' => [
                [
                    'key'          => 'course_by_arrangement',
                    'label'        => 'By arrangement',
                    'type'         => 'checkbox',
                    'instructions' => 'Shown on the site and never sold: each member is given access in the admin.',
                ],
                [
                    'key'        => 'course_files',
                    'label'      => 'Files',
                    'type'       => 'repeater',
                    'layout'     => 'table',
                    'sub_fields' => [
                        ['key' => 'file', 'label' => 'File', 'type' => 'file'],
                        ['key' => 'title', 'label' => 'Called', 'type' => 'text'],
                    ],
                ],
            ],

            // A MODULE IS ITS TITLE, ITS SUMMARY (the excerpt) AND ITS PICTURE
            // (the featured image): the entry's own parts, no fields of its own.
            'module' => [],

            // A LESSON: its text is the entry's, and its one video a pasted
            // embed, kept as the provider's own code (`Html\Embed`).
            'lesson' => [
                [
                    'key'          => 'lesson_video',
                    'label'        => 'Video',
                    'type'         => 'rich_text',
                    'instructions' => 'Paste the video\'s embed code from Vimeo or YouTube (its Share or Embed option).',
                ],
                [
                    'key'   => 'lesson_duration',
                    'label' => 'Minutes',
                    'type'  => 'number',
                    'min'   => '0',
                    'width' => 'third',
                ],
                [
                    'key'          => 'lesson_free_preview',
                    'label'        => 'Free preview',
                    'type'         => 'checkbox',
                    'width'        => 'two-thirds',
                    'instructions' => 'Open to everyone, without the course.',
                ],
                [
                    'key'        => 'lesson_files',
                    'label'      => 'Files',
                    'type'       => 'repeater',
                    'layout'     => 'table',
                    'sub_fields' => [
                        ['key' => 'file', 'label' => 'File', 'type' => 'file'],
                        ['key' => 'title', 'label' => 'Called', 'type' => 'text'],
                    ],
                ],
            ],

            // Post archetype: no extra fields (uses supports: title, content, thumbnail, excerpt)
            default => [],
        };
    }

    /**
     * Return the default supports checkboxes for an archetype.
     *
     * @return string[]
     */
    public static function getSupports(string $archetype): array
    {
        return match ($archetype) {
            'post'    => ['title', 'content', 'thumbnail', 'excerpt'],
            'event'   => ['title', 'content', 'thumbnail'],
            'listing' => ['title', 'thumbnail'],
            'product' => ['title', 'content', 'thumbnail'],
            'bookable' => ['title', 'content', 'thumbnail', 'excerpt'],
            'rentable' => ['title', 'content', 'thumbnail', 'excerpt'],
            // Its heading and its message: drawn over the page, not on one.
            'announcement' => ['title', 'content'],
            'course'  => ['title', 'content', 'thumbnail', 'excerpt'],
            // The summary is its excerpt and its picture its featured image.
            'module'  => ['title', 'thumbnail', 'excerpt'],
            'lesson'  => ['title', 'content'],
            default   => ['title', 'content', 'thumbnail', 'excerpt'],
        };
    }

    /**
     * The archetype's own GLYPH — archetype key => icon slug.
     *
     * It answers the question the two Content Type screens have to answer:
     * **what kind of content is this?** The archetype decides the fields, the
     * entry form and the public page, and a kind announced only by printing its
     * name in a chip is told, not shown — on the screen a site owner uses to
     * build their content model.
     *
     * ── WHY NOT THE MENU ICON'S SLUG ────────────────────────────────────────
     * The DEFAULT `menu_icon` for a type of each archetype — `calendar` for an
     * event, `file-text` for a post — would make the content types list draw
     * the type's chosen glyph and this one side by side, and they would usually
     * be the SAME MARK TWICE on one row. They are two different facts that
     * coincide by default: the menu icon is the mark its author picked for the
     * sidebar, and this is what kind of thing the type is. Each slug below is
     * taken from `describe()`'s own sentence instead, and none of them collides
     * with a glyph offered in the Glyph picker.
     *
     * Every slug is a real file in `www/admin/assets/icon/` — a glyph registry
     * that has gone stale renders NOTHING at all, which reads as "this row has
     * no kind".
     *
     * @return array<string, string>
     */
    public static function glyphs(): array
    {
        return [
            // "rich content in a feed" — lines of prose, not a document icon.
            // `file` is what the Glyph picker's Document option resolves to.
            'post'    => 'align-left',
            // "anchored to a TIME". Not `calendar`, which is the Glyph picker's
            // Calendar option and the obvious menu icon for an events type.
            'event'   => 'clock',
            // "shown as CARDS" — `table-cells-large`, not `table-cells`. The
            // dense grid renders as a smudge at the 12px the chip draws it at.
            // Four big cells survive the size and say "cards" better than
            // sixteen small ones.
            'listing' => 'table-cells-large',
            // "something with a transaction".
            'product' => 'box-open',
            // "a time booked": a day with one added to it. Not `calendar`,
            // the Glyph picker's Calendar option.
            'bookable' => 'calendar-plus',
            // "out and back": rented by the day.
            'rentable' => 'arrow-right-arrow-left',
            // "a notice across the site".
            'announcement' => 'bell',
            // "a place kept in a long read": where a member is in a course.
            'course'  => 'bookmark',
            'module'  => 'list-ol',
            'lesson'  => 'circle-play',
        ];
    }

    /**
     * The glyph slug for one archetype.
     *
     * Falls back to `post`'s mark for an unknown key, matching every other
     * accessor here — `getFields()`, `getSupports()` and `describe()` all treat
     * `post` as the default archetype.
     */
    public static function getIcon(string $archetype): string
    {
        return self::glyphs()[$archetype] ?? self::glyphs()['post'];
    }

    /**
     * What an archetype MEANS, in the words a site owner would use.
     *
     * ── WHY THIS EXISTS ─────────────────────────────────────────────────────
     * Labelling these rows with the name of the field group each one generates
     * — `Post — Article details` — on the reasoning that an archetype IS a
     * field group does not avoid explaining the concept; it leaves the concept
     * unexplained and answers a question nobody asked. "Article details" does
     * not tell anyone whether News is a Post or a Listing.
     *
     * So each archetype has one plain sentence saying what it means, kept in
     * one place so the form, the list and anything else read the same sentence.
     *
     * ARCHETYPES ARE ADDITIVE. A type may declare one or more, which is why the
     * control is a checkbox list and not a picker, and why the copy has to say
     * so out loud rather than leaving it to be discovered.
     */
    public static function describe(string $archetype): string
    {
        return match ($archetype) {
            'event'   => 'anchored to a time — start and end, location, a calendar view',
            'listing' => 'a record in a directory — people, places, clubs, shown as cards',
            'product' => 'something with a transaction — price, options, a buy action',
            'bookable' => 'booked at its times — a tour, a class, a session, priced per person, a product too',
            'rentable' => 'rented by the day — its units, its daily, weekly and monthly rates and a deposit, a product too',
            'announcement' => 'a notice on the site\'s pages — a banner, a pop-up or a slide-in, between its dates',
            'course'  => 'something taught — modules of lessons, sold or free, opened to its members',
            'module'  => 'a part of a course — its lessons, in order, under a title and a summary',
            'lesson'  => 'one lesson of a module — its text, a video, its files and minutes',
            default   => 'rich content in a feed — news, articles, anything dated',
        };
    }

    /**
     * The heading above an archetype's group of fields, on the edit screen.
     *
     * Named for what the fields *are* rather than for the archetype they came
     * from. "Event Fields" and "Listing Fields" describe the CMS's internal
     * taxonomy to someone who has never heard of an archetype and does not need
     * to; "Date and location" describes what they are about to fill in.
     */
    public static function getGroupTitle(string $archetype): string
    {
        return match ($archetype) {
            'event'   => 'Date and location',
            'listing' => 'Contact details',
            'product' => 'Price and plan',
            'bookable' => 'Length and group',
            'rentable' => 'Rates and deposit',
            'announcement' => 'Where and how it shows',
            'course'  => 'The course',
            'module'  => 'The module',
            'lesson'  => 'The lesson',
            default   => 'Article details',
        };
    }

    /**
     * Are this type's entries ordered BY HAND, or by date?
     *
     * ── WHY THIS IS ONE FUNCTION AND NOT THREE COPIES ───────────────────────
     * `Post::all()`, the public archive and the entry form's Position panel all
     * need this rule, and the entry form's copy is what decides whether the
     * owner is SHOWN a control. Copies of a rule that decides whether a control
     * exists and whether anything reads it will eventually disagree, and the
     * shape of that disagreement is a box the owner fills in that changes
     * nothing.
     *
     * ── AND WHY AN EVENT IS NEVER HAND-ORDERED ──────────────────────────────
     * A ticketed event carries `event` AND `product`, so a plain
     * `in_array('listing') || in_array('product')` would make it hand-ordered —
     * while the public archive sorts events by their start date regardless,
     * because nobody wants next term's formal listed above tomorrow's meeting.
     * The result would be a Position box on every event, with a number in it,
     * that the public page ignores.
     *
     * An event's order is its DATE.
     *
     * @param string[] $archetypes
     */
    public static function isHandOrdered(array $archetypes): bool
    {
        if (in_array('event', $archetypes, true)) {
            return false;
        }

        // A MODULE AND A LESSON keep the order the course's curriculum gives them.
        if (in_array('module', $archetypes, true) || in_array('lesson', $archetypes, true)) {
            return true;
        }

        return in_array('listing', $archetypes, true)
            || in_array('product', $archetypes, true);
    }

    /**
     * Merge fields from multiple archetypes, deduplicating by key.
     *
     * @param  string[] $archetypes
     * @return array<int, array<string, mixed>>
     */
    public static function getMergedFields(array $archetypes): array
    {
        $merged = [];
        $seen   = [];

        foreach ($archetypes as $archetype) {
            foreach (self::getFields($archetype) as $field) {
                if (!in_array($field['key'], $seen, true)) {
                    $merged[] = $field;
                    $seen[]   = $field['key'];
                }
            }
        }

        return $merged;
    }

    /**
     * Merge supports from multiple archetypes (union).
     *
     * @param  string[] $archetypes
     * @return string[]
     */
    public static function getMergedSupports(array $archetypes): array
    {
        $merged = [];
        foreach ($archetypes as $archetype) {
            $merged = array_merge($merged, self::getSupports($archetype));
        }
        return array_values(array_unique($merged));
    }
}
