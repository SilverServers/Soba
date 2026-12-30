<?php

declare(strict_types=1);

use Cms\ContentType\ArchetypeDefaults;
use Cms\ContentType\FieldRenderer;
use Cms\Helpers\Asset;
use Cms\Helpers\Dates;
use Cms\Helpers\TermRenderer;
use Cms\Helpers\Url;
use Cms\Models\Term;
use Cms\SEO\Head;
use Cms\Security\Csrf;
use Cms\Ui\Sidebar;
use Cms\Ui\Status;
use Cms\Ui\VariableEditor;

/**
 * THE ENTRY FORM — one screen, every Content Type, create and edit both.
 *
 * The last of the five screens that cover every registered Content Type. Like
 * `list.php`, nothing in here is per-type except what the Registry hands it: the
 * labels, the glyph, `supports`, the fields and the attached taxonomies.
 *
 * ── ONE FORM, TWO COLUMNS ───────────────────────────────────────────────────
 * `.panel__grid` — the entry's own substance on the left, everything ABOUT it on
 * the right. Both columns are inside the SAME `<form>`, because they save
 * together; a right-hand column that posts separately is two saves the author
 * has to remember to do in the right order.
 *
 * The form is the page's substance, so every card is SHARP (`--r-none`).
 * `.form-card` is already that — see core.css §4: the form that a /new or
 * /edit page exists to show takes `--r-none`.
 *
 * ── WHAT CARRIES EACH FACT ──────────────────────────────────────────────────
 *   is this live, and how       the status chip in the header — the SAME chip
 *                               the list uses, so the two screens agree
 *   what is wrong with my input the `.alert--danger` block, once, at the top
 *   what will the URL be        the ADDRESS ROW in the title card — the real URL
 *                               with the editable part underlined, and a live
 *                               link when the entry actually resolves
 *   what image is attached      the THUMBNAIL, never the attachment id
 *   how many past versions      the count on the History rows, not a paragraph
 *   is this field required      the word beside its label, not a red asterisk
 *
 * ── THE TITLE CARD ──────────────────────────────────────────────────────────
 * Title and slug are NOT in the two-column grid. They sit in a full-width card
 * above it — `partials/title-card.php`, shared with the Pages form — because the
 * title is the entry's substance and the slug is a URL rather than a field.
 *
 * Two identical 13px boxes stacked in the main column would make the most
 * important control on the screen indistinguishable from a technical
 * derivative of it. The h1 shows the KIND ("Edit news item"), not the entry's
 * name: the name is in the title card, editable, and an h1 repeating it would
 * make the editable copy the less prominent of the two.
 *
 * ── THE EXCERPT, AND WHY IT NEEDS ITS COLUMN ────────────────────────────────
 * The excerpt box is backed by `posts.excerpt` (migration 053). Without a
 * column, a box would accept text, look saved and drop it on every submit —
 * a missing control that lies. It posts `excerpt`; the controller writes it
 * only when that key is present.
 *
 * @var array<string, mixed>            $user
 * @var array<string, mixed>            $contentType
 * @var array<string, mixed>|null       $post             null on create
 * @var array<string, mixed>|null       $copied           on create, the entry this one starts from (`Content\Copy`)
 * @var array<string, mixed>            $start            on create, what the boxes start at: nothing, or a copy's row
 * @var array<string, mixed>            $meta
 * @var list<string>                    $errors
 * @var array<string, mixed>            $cptTaxonomies
 * @var array<string, list<array>>      $assignedTerms
 * @var int                             $featuredImageId
 * @var string|null                     $seoTitle
 * @var string|null                     $metaDescription
 * @var list<array<string, mixed>>      $revisions        showEdit() only
 * @var bool                            $saved            handleUpdate() only
 */

$label       = (string) $contentType['label'];
$labelSingle = (string) $contentType['label_single'];
$adminSlug   = (string) $contentType['admin_slug'];
// The type's Public URL, '' when its entries have no page of their own
// (`Registry::hasPages()`): then the title card is the title alone, and there
// is no View, no share link and no Search engines panel.
$publicSlug  = (string) \Cms\ContentType\Registry::publicSlug((string) $contentType['key']);
$hasPages    = $publicSlug !== '';
$supports    = (array) ($contentType['supports'] ?? []);
$fields      = (array) ($contentType['fields'] ?? []);
$archetypes  = (array) ($contentType['archetypes'] ?? []);

// ── IS THIS TYPE ARRANGED BY HAND? ──────────────────────────────────────────
// A feed is chronological and nobody orders it; a roster and a price list are
// arranged by a person. Only the second kind gets a Position control, because a
// control that does nothing is the same lie as a field nothing renders.
//
// The test is the shared function below, not a copy written out by hand: a
// hand-written OR would give a ticketed event (`event` + `product`) a Position
// box, while the public archive sorts events by their start date and ignores
// it. A comment asserting that three copies agree is not a mechanism that makes
// them agree — the shared function is.
$handOrdered = ArchetypeDefaults::isHandOrdered($archetypes);

$isNew = ($post ?? null) === null;
$id    = $isNew ? 0 : (int) $post['id'];
// WHAT THE BOXES START AT: the entry's own; on a new one nothing, or, copied
// from another, that one's (`Content\Copy`).
$copied = $copied ?? null;
$start  = $post ?? ($start ?? []);

// Only showEdit() loads these; the create and re-render paths do not set them
// at all, and an undefined variable in a template is a warning in the log on
// every save. Default them HERE rather than making four controllers agree.
$revisions = $revisions ?? [];
// A COURSE AUTHOR edits; a translation, a copy or the trash is an
// administrator's (`Auth\CourseAuthorDoor`).
$courseAuthor = \Cms\Auth\Auth::isCourseAuthor();
// A COURSE PUBLISHED UNFINISHED ASKS FIRST (`Content\Courses::missing()`):
// what it lacks, while it is not on the site; entry-form.js arms the question
// when Published is chosen, and the form is sent as its Save sends it.
$publishMissing = !$isNew && isset($post['id']) && \Cms\Content\Courses::isCourseType((string) $contentType['key'])
    && (string) ($post['status'] ?? '') !== 'published' ? \Cms\Content\Courses::missing($post) : [];
$publishAsk = $publishMissing === [] ? '' : ' data-confirm-request'
    . ' data-publish-ask="' . h('Publish “' . (string) ($post['title'] ?? '') . '” with ' . (count($publishMissing) > 1
        ? implode(', ', array_slice($publishMissing, 0, -1)) . ' and ' . end($publishMissing) : $publishMissing[0]) . '?') . '"'
    . ' data-publish-ask-detail="' . h('It goes on the site as it is now: visitors can find it straight away.') . '"';
$saved     = $saved     ?? false;
$authors   = $authors   ?? null;   // ContentTypeController::authorChoices(); null for an author
$errors    = $errors    ?? [];

// On a failed submit the form must come back wearing what the AUTHOR typed, not
// what is in the database — otherwise a validation error silently discards the
// edit it is complaining about. `$_POST` wins whenever there is one.
/**
 * What to show in a field: what was TYPED while the save has not happened, and
 * what is STORED once it has.
 *
 * ── THE `$saved` CONDITION IS NOT A DETAIL ─────────────────────────────────
 * Preferring `$_POST` is right on a FAILED save — an author whose slug clashed
 * must not lose the paragraph they wrote. It is wrong on a SUCCESSFUL one:
 *
 * `Html\Sanitizer` cleans content on the way into the database. Post
 * `<p>kept</p><script>alert(1)</script>`, and what is stored is `<p>kept</p>` —
 * but a screen re-rendered from `$_POST` would show the script still there.
 * The author would see markup the site will never serve, believe it saved, and
 * find out otherwise the next time they open the page.
 *
 * Once the record has been written it is the only truthful thing on the screen.
 */
$val = static function (string $key, mixed $fallback = '') use ($start, $saved): string {
    if (!$saved && isset($_POST[$key]) && !is_array($_POST[$key])) {
        return (string) $_POST[$key];
    }
    return (string) ($start[$key] ?? $fallback ?? '');
};

// A NEW ENTRY STARTS AT ITS TYPE'S STATUS (`Registry::defaultStatus()`):
// Private unless the type says Published.
$status = $val('status', $isNew ? \Cms\ContentType\Registry::defaultStatus((string) $contentType['key']) : 'private');

$action    = $isNew
    ? Url::admin($adminSlug . '/new')
    : Url::admin($adminSlug . '/' . $id . '/edit');
$pageTitle = $isNew ? 'Add ' . $labelSingle : (string) $post['title'];

// A public URL exists only when the type HAS public routes AND this entry is
// reachable at one. A "view" control leading to a 404 is worse than none.
//
// ── REACHABLE BY THE PERSON LOOKING AT THIS SCREEN ──────────────────────────
// Not `status === 'published'`: that would take the address on a Private entry
// and render it as dead text with no view control, which is a feature removed
// rather than a 404 prevented.
//
// The audience for this control is an ADMIN WHO IS SIGNED IN, and every status
// except `trash` opens for them: `published` for anyone, `private` because
// `PostController` gates it on `Auth::check()` and they pass it, `password`
// because the controller asks for the password and lets them in. Only `trash`
// is excluded by `findBySlug()` and genuinely 404s, and a new entry has no
// address yet because it has no saved slug.
// A TRANSLATION OF ONE THAT SELLS (`Content\Translation::sellsOriginal()`)
// sells its original's product: no product field or option of its own here,
// and a line saying whose it sells, linked.
$sellsOriginal = !$isNew && \Cms\Content\Translation::sellsOriginal($post);
$soldAs        = $sellsOriginal ? \Cms\Content\Translation::original('posts', $post) : null;

$viewUrl = (!$isNew && $hasPages && (string) $post['status'] !== 'trash')
    ? Url::entry($post, $publicSlug)
    : null;

ob_start();
?>
<?php // `--editor` IS WHAT TURNS ON THE FULL-HEIGHT CHAIN (admin.css §7b). It is a
      // page-level modifier and not a rule on `.form-main`, because the height
      // has to come from the page down; a class further in cannot invent one. ?>
<div class="page page--editor">

    <form method="post" action="<?= h($action) ?>" class="editor-form"<?= \Cms\Ui\KeepWriting::attributes($adminSlug . ':' . ($copied !== null ? 'copy-' . (int) $copied['id'] . ':' : '') . ($isNew ? 'new' : $id), $saved, $errors !== [], $isNew ? null : 'post:' . $id) ?><?= $publishAsk ?>>
        <?= Csrf::field() ?>

        <?php // THE BACK LINK AND THE SAVE BUTTON SHARE ONE ROW, at the top —
              // and the row is inside the form, because the button submits it.
              // See partials/form-topbar.php. ?>
        <?php
        $backUrl   = Url::admin($adminSlug);
        $backLabel = $label;
        $saveLabel = $isNew ? 'Create ' . $labelSingle : 'Save changes';
        require ROOT_PATH . '/admin/templates/partials/form-topbar.php';
        ?>

    <?php if ($saved): ?>
        <?php // The SHAPE of an alert with no alert COLOUR: a save that worked
              // is not a fault, and amber here would make "it worked" look like
              // a broken deploy. It reports what happened and gets out of the
              // way — no "Success!", no advice on what to do next. ?>
        <div class="flashes">
            <div class="flash flash--success"><?= h($labelSingle) ?> saved.</div>
        </div>
    <?php endif; ?>

    <?php if ($copied !== null): ?>
        <?php $copyOf = ['id' => (int) $copied['id'], 'title' => (string) $copied['title'], 'edit' => $adminSlug . '/' . (int) $copied['id'] . '/edit',
                         'create' => $saveLabel, 'along' => \Cms\Content\Copy::along($copied)]; ?>
        <div class="flashes">
            <?php require ROOT_PATH . '/admin/templates/partials/copy-of.php'; ?>
        </div>
    <?php endif; ?>

    <?php if ($errors !== []): ?>
        <?php // --danger is painted only on a CLOSED list of places, and the
              // block-level notice, with its own box and its own glyph, is the
              // first of them. One alert listing every problem, not one per
              // field — a column of
              // red boxes is a wall, and the fields themselves carry `required`
              // so the browser points at the offending one. ?>
        <div class="alert alert--danger">
            <?= icon('triangle-exclamation', 'alert__icon icon', '', 18) ?>
            <div class="alert__body">
                <p class="alert__title">
                    <?= count($errors) === 1 ? 'One thing needs fixing' : count($errors) . ' things need fixing' ?>
                </p>
                <ul class="alert__text">
                    <?php foreach ($errors as $error): ?>
                        <li><?= h($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    <?php endif; ?>

    <?php require ROOT_PATH . '/admin/templates/partials/keep-writing.php'; ?>

        <div class="panel__grid">

            <?php // ── THE ENTRY ITSELF ────────────────────────────────────
                  //
                  // ONE CARD, THREE SECTIONS, hairlines between them — not three
                  // bordered boxes stacked with a gap. See core.css §4. ?>
            <div class="form-main">

                                                                    <?php
                    // THE TITLE CARD, full width above the grid — the same partial the Pages
                    // form uses. The title is the entry's substance and the slug is a URL,
                    // not a field; see partials/title-card.php.
                    // THE TYPE'S OWN WORD for it, such as Name, else "{Singular} title"
                    // (`Registry::titleLabel()`).
                    $titleLabel = \Cms\ContentType\Registry::titleLabel((string) $contentType['key']);
                    $titleValue = $val('title');
                    // A TITLE MADE FROM FIELDS (`ContentType\Patterns`): the box
                    // may be left blank and shows what the pattern makes, and
                    // an entry still titled by it shows its title there, so its
                    // next save makes it again from what its fields hold then.
                    $titlePattern     = \Cms\ContentType\Patterns::titlePattern((string) $contentType['key']);
                    $titleRequired    = $titlePattern === '';
                    $titlePlaceholder = $titlePattern === '' ? null : \Cms\ContentType\Patterns::hint($titlePattern, (string) $contentType['key']);
                    if ($titlePattern !== '' && !$isNew && $titleValue !== '' && ($saved || !isset($_POST['title']))
                        && $titleValue === \Cms\ContentType\Patterns::fill($titlePattern, (string) $contentType['key'], $meta,
                            array_map(static fn (array $rows): array => array_map(static fn (array $t): int => (int) $t['id'], $rows), $assignedTerms ?? []), $id)) {
                        $titlePlaceholder = $titleValue;
                        $titleValue       = '';
                    }
                    // AN ADDRESS MADE BY ITS PATTERN does not follow the title as
                    // it is typed; until the first save, the row shows its shape.
                    $slugPattern      = \Cms\ContentType\Patterns::slugPattern((string) $contentType['key']);
                    $permalinkFollows = $slugPattern === '';
                    $slugHint         = $slugPattern === '' ? '' : \Cms\Helpers\Slug::clean(\Cms\ContentType\Patterns::hint($slugPattern, (string) $contentType['key']));
                    // Under its language's prefix, for a translation (/fr/news/).
                    $slugLang   = (string) ($start['lang'] ?? '');
                    $slugPrefix = rtrim(Url::public(trim(($slugLang !== '' ? $slugLang . '/' : '') . $publicSlug, '/')), '/') . '/';
                    $slugValue  = $val('slug');
                    // The address's own end: the preview is the address, so it
                    // ends the way the site's addresses do.
                    $slugSuffix = Url::trailingSlash() ? '/' : '';
                    // A LINK ONLY IF IT RESOLVES — the same condition $viewUrl uses above.
                    $slugIsLive = $viewUrl !== null;
                    // NO ADDRESS ROW for a type whose entries have no pages: the
                    // slug is still kept, as data, in the card's hidden input.
                    $titleHasAddress = $hasPages;
                    // AN ANNOUNCEMENT HAS NO PAGE, but it shows on the site's:
                    // its screen links to one with it shown, for the signed-in.
                    $titlePreview = !$isNew && in_array(\Cms\Site\Announcements::ARCHETYPE, $archetypes, true)
                        && (string) $post['status'] !== 'trash'
                        ? \Cms\Site\Announcements::previewUrl($id, (string) (\Cms\Models\Meta::get($id, 'announcement_show_on') ?? ''),
                            (string) (\Cms\Models\Meta::get($id, 'announcement_placement') ?? ''))
                        : null;
                    // $viewUrl is already computed above; the partial puts the
                    // view-on-site control next to the address it opens.
                    require ROOT_PATH . '/admin/templates/partials/title-card.php';
                    ?>

                <div class="form-card">

                    <?php
                    // ONE SECTION PER FIELD GROUP, HEADED BY THE GROUP'S NAME.
                    //
                    // The field group editor tells its author, in help text
                    // under the box, that the name "appears as the heading above
                    // these fields on the entry form", and this is where that
                    // holds. `_group_title` is put on each field by
                    // ContentTypeSchema::mergeFields(), the one place the merge
                    // happens. Code-registered fields carry no group, so they
                    // keep the "<Type> details" heading.
                    //
                    // AND THE MARK EACH SECTION WEARS: an archetype's group its
                    // archetype's own mark, a group somebody wrote the generic
                    // list mark (`Sections::glyphs()`).
                    //
                    // AND WHERE EACH GOES (migration 149): a group's own Position
                    // (`_group_position`), else its type's (`'fields_position'`,
                    // `Registry::fieldsPosition()`): High between the title and
                    // the text, Normal after it, Side in the column beside. A
                    // type whose fields are the point opens on them, on a phone
                    // as on a desk.
                    $sections    = [];
                    $sectionIcon = [];
                    $sectionAt   = [];
                    $typeAt      = \Cms\ContentType\Registry::fieldsPosition((string) $contentType['key']);
                    $shownFields = $sellsOriginal
                        ? array_filter($fields, static fn (array $f): bool => ($f['_archetype_key'] ?? '') !== 'product' && !str_starts_with((string) ($f['key'] ?? ''), 'product_'))
                        : $fields;
                    // A COURSE AUTHOR DOES NOT SET WHAT A COURSE SELLS FOR: its
                    // price and sale are an administrator's (`Product::PRICE_KEYS`),
                    // not drawn here, kept as stored on a save, and said instead.
                    // Its options only where it has an Options card at all: one
                    // with options from before (`Variation::cardFor()`).
                    $priceSaid = null;
                    if ($courseAuthor && in_array('product', $archetypes, true)) {
                        $shownFields = array_filter($shownFields, static fn (array $f): bool => !in_array((string) ($f['key'] ?? ''), \Cms\Commerce\Product::PRICE_KEYS, true));
                        $priceCents  = \Cms\Commerce\Money::parse((string) ($meta[\Cms\Commerce\Product::PRICE] ?? ''));
                        $priceSaid   = ($priceCents === null ? 'This course has no price' : 'This course sells for ' . \Cms\Commerce\Money::format($priceCents))
                            . (\Cms\Commerce\Variation::cardFor((string) $contentType['key'], $id)
                                ? '. Its price, its sale and its options are set by an administrator.'
                                : '. Its price and its sale are set by an administrator.');
                    }
                    // THE PAGES THE THEME KEEPS ONE OFF, under how it is shown: a
                    // pop-up for a page that takes none would never be seen, and
                    // its screen is where that is found out.
                    $themeSays = in_array(\Cms\Site\Announcements::ARCHETYPE, $archetypes, true) ? \Cms\Site\Announcements::themeSays() : '';
                    foreach ($shownFields as $field) {
                        if ($themeSays !== '' && ($field['key'] ?? '') === 'announcement_placement') {
                            $field['description'] = trim(($field['description'] ?? $field['instructions'] ?? '') . ' ' . $themeSays);
                        }
                        $heading = (string) ($field['_group_title'] ?? ($labelSingle . ' details'));
                        $sections[$heading][] = $field;
                        if (!isset($sectionIcon[$heading])) {
                            $key = (string) ($field['_archetype_key'] ?? '');
                            $sectionIcon[$heading] = $key !== ''
                                ? ArchetypeDefaults::getIcon($key)
                                : \Cms\Ui\Sections::glyphs()['fields'];
                            $at = (string) ($field['_group_position'] ?? '');
                            $sectionAt[$heading] = in_array($at, ['high', 'normal', 'side'], true) ? $at : $typeAt;
                        }
                    }
                    // WHAT A COURSE SELLS FOR, said in its product section, where
                    // its price would be; in a section of its own only when that
                    // section has no field left to draw.
                    $sectionNote = [];
                    if ($priceSaid !== null) {
                        foreach ($sections as $heading => $sectionFields) {
                            foreach ($sectionFields as $field) {
                                if (($field['_archetype_key'] ?? '') === 'product') {
                                    $sectionNote[$heading] = $priceSaid;
                                    break 2;
                                }
                            }
                        }
                    }
                    // EACH SECTION AT ONE PLACE, rendered by the one renderer that
                    // also sanitizes and validates its fields.
                    //
                    // A TWELVE-COLUMN GRID: the Presentation tab offers four
                    // widths, and halves and thirds share no denominator below
                    // twelve. A width written to the database and consumed by
                    // nothing would be help text making a claim about behaviour
                    // that is not true. A failed submit re-renders with $_POST.
                    // A NEW ENTRY'S BOXES START WITH EACH FIELD'S `default`; a copy's
                    // with what its original holds.
                    $fresh = $isNew && ($copied ?? null) === null;
                    $drawFields = static function (string $where) use ($sections, $sectionIcon, $sectionAt, $sectionNote, $meta, $fresh): void {
                        foreach ($sections as $heading => $sectionFields) {
                            if ($sectionAt[$heading] !== $where) {
                                continue;
                            }
                            echo '<div class="form-card__section" data-fields-at="' . h($where) . '">'
                               . '<h2 class="form-card__title">' . icon($sectionIcon[$heading], 'icon icon--sm') . h((string) $heading) . '</h2>';
                            // IN THE PLACE OF THE FIELDS IT STANDS FOR, the first of the section's.
                            if (isset($sectionNote[$heading])) {
                                echo '<p class="form-help form-help--lead" data-price-said>' . h($sectionNote[$heading]) . '</p>';
                            }
                            echo '<div class="form-grid form-grid--12">';
                            foreach ($sectionFields as $field) {
                                $postKey = 'field_' . $field['key'];
                                echo FieldRenderer::renderField($field, array_key_exists($postKey, $_POST) ? $_POST[$postKey]
                                    : ($meta[$field['key']] ?? ($fresh ? FieldRenderer::starting($field) : null)));
                            }
                            echo '</div></div>';
                        }
                    };
                    $drawFields('high');
                    ?>

                    <?php if (in_array('content', $supports, true)): ?>
                    <?php // `--fill` HANDS THE LEFTOVER HEIGHT DOWN to the
                          // textarea — see admin.css §7b. It marks the ONE
                          // section on the form that should absorb the space;
                          // put it on two and they fight over it.
                          //
                          // A CONTENT TYPE THAT DOES NOT `support` CONTENT has
                          // no `--fill` section at all, and the chain simply
                          // does nothing: the card sizes to its fields and the
                          // column ends where it ends. That is correct — there
                          // is no body field to give the space to. ?>
                    <div class="form-card__section form-card__section--fill">
                        <?php // THE MIDDLE RUNG. Without it the main column would
                              // run from a 26px page title straight to a 12px
                              // field label, while the ASIDE has 15px headings on
                              // every section — the secondary column better
                              // structured than the primary one. Title and slug
                              // are in the title card above; this is the body. ?>
                        <?php // THE HEADING STAYS, AND IT IS A SECTION HEADING.
                              // A label is not a caption: it is what tells you
                              // the box is yours to type in, and without one the
                              // field reads as an empty broken box.
                              //
                              // As a 12px `.label` it would be the ONLY section
                              // on the card without a heading band, directly
                              // above `Price and plan`, which has one: two peer
                              // sections of one card, drawn at two different
                              // levels. It is the same rung as the field group
                              // sections below it, so it is drawn on that rung.
                              //
                              // The control keeps its accessible name through
                              // `aria-label` rather than a second visible copy
                              // of the word. ?>
                        <?= panel_title('Content', 'body') ?>
                        <div class="field">
                            <?php // THE RICH-TEXT EDITOR BINDS HERE. `editor.js` hides this
                                  // textarea and puts a toolbar and a
                                  // contenteditable surface beside it — but THE
                                  // TEXTAREA IS STILL WHAT POSTS, so with
                                  // JavaScript off, or if that file fails to
                                  // load, this is a plain textarea that works.
                                  //
                                  // The editor is authored here, with no
                                  // third-party dependency.
                                  //
                                  // The GUARANTEE is `Html\Sanitizer`, applied
                                  // in `Post::create/update`, not by the editor
                                  // — content from an import or a hand-made
                                  // POST is cleaned the same way.
                                  //
                                  // No `rows`: .textarea--tall in core.css §4
                                  // sizes it, so the height is a stylesheet fact
                                  // rather than a line count in six templates. ?>
                            <textarea class="textarea textarea--tall" id="f-content" name="content"
                                      aria-label="Content"
                                      placeholder="Write here&hellip;" data-editor><?= h($val('content')) ?></textarea>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if (in_array('excerpt', $supports, true)): ?>
                    <?php // ── THE EXCERPT — migration 053 ─────────────────────
                          // Under the body: the summary is read after the
                          // thing it summarises. A plain textarea, because it is plain
                          // text (`Post::cleanExcerpt()`) — an editor toolbar
                          // over two sentences would offer formatting the card
                          // then throws away.
                          //
                          // The help line is the one fact the box cannot show:
                          // where these words go. Both places are real —
                          // `Post::summary()` for every card and `PostController`
                          // for the description — and so is the fallback. ?>
                    <div class="form-card__section">
                        <?= panel_title('Excerpt', 'excerpt') ?>
                        <div class="field">
                            <textarea class="textarea" id="f-excerpt" name="excerpt" rows="3"
                                      aria-label="Excerpt"
                                      placeholder="A sentence or two about this <?= h(strtolower($labelSingle)) ?>."><?= h($val('excerpt')) ?></textarea>
                            <p class="form-help">
                                Shown on listing cards, and in search results when the
                                description under Search engines is blank. Leave it empty
                                to use the start of the text.
                            </p>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if ($fields !== []): ?>
                        <?php $drawFields('normal'); ?>
                    <?php endif; ?>

                    <?php // ── ITS CHILDREN, ON ITS OWN SCREEN ─────────────────
                          // Each child type its definition names
                          // (`ContentType\Children`), as a panel of rows, each
                          // saved by itself through the child's own checks
                          // (`Ui\ChildRows`, child-rows.js). On a new entry, the
                          // line that says they come once it is saved: a row
                          // belongs to an id it has not got yet. ?>
                    <?php foreach (\Cms\ContentType\Children::forType((string) $contentType['key']) as $childPanel): ?>
                        <?= \Cms\Ui\ChildRows::panel($isNew ? null : $post, $childPanel, $labelSingle) ?>
                    <?php endforeach; ?>

                    <?php // ── AN ITEM RENTED BY THE DAY: ITS UNITS ────────────
                          // Each with its number and a serial number staff
                          // alone see, saved with the entry (`Rentals\Units`);
                          // a refused save draws the rows again as typed. ?>
                    <?php if (\Cms\Rentals\Item::isType((string) $contentType['key'])): ?>
                        <?= \Cms\Rentals\Units::card($isNew ? null : $post,
                                ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['rental_units_card'])
                                    ? (is_array($_POST['rental_units'] ?? null) ? $_POST['rental_units'] : []) : null) ?>
                    <?php endif; ?>


                    <?php // ── SOLD IN MORE THAN ONE FORM ──────────────────────
                          // Only for a type that carries the `product` kind, and
                          // only once it has been saved — a variant belongs to a
                          // post id, and an unsaved entry has not got one. A
                          // panel drawn on a new entry would be a table that
                          // silently throws away whatever was typed into it.
                          //
                          // ROWS, TYPED OR MADE. Three options are quicker
                          // typed; fifteen sizes and colours are made from the
                          // terms ticked on the product ("Make options" below).
                          // Either way each is a row, with its own count.
                          //
                          // IT IS A REPEATER, in markup and in hooks.
                          // `entry-form.js` already listens for
                          // `[data-repeater-add]` and `[data-repeater-remove]`
                          // on the document and clones
                          // `[data-repeater-template]`, so this panel needs no
                          // script of its own; a `variations.js` doing the
                          // identical job would be a second copy.
                          //
                          // Without JavaScript the rows that EXIST still render
                          // and still save; only "Add an option" stops working,
                          // which is the degraded state this admin asks for
                          // rather than a panel that does nothing at all. ?>
                    <?php // ON A NEW PRODUCT TOO. It appeared only after the first
                          // save, so a product sold in sizes was saved once without
                          // them; `handleCreate()` keeps the rows now as
                          // `handleUpdate()` does. ?>
                    <?php if ($soldAs !== null): ?>
                        <div class="form-card__section" data-sells-original>
                            <h2 class="form-card__title">
                                <?= icon(ArchetypeDefaults::getIcon('product'), 'icon icon--sm') ?><?= h(ArchetypeDefaults::getGroupTitle('product')) ?>
                            </h2>
                            <p class="form-help">Sells <a class="link" href="<?= h(Url::admin($adminSlug . '/' . (int) $soldAs['id'] . '/edit')) ?>"><?= h((string) $soldAs['title']) ?></a>, with its price, code, stock and options.</p>
                        </div>
                    <?php endif; ?>
                    <?php if ($priceSaid !== null && $sectionNote === []): ?>
                        <?php // WHAT IT SELLS FOR, said to a Course author, who sets none of
                              // it: here only when its product section has nothing left. ?>
                        <div class="form-card__section">
                            <h2 class="form-card__title"><?= icon(ArchetypeDefaults::getIcon('product'), 'icon icon--sm') ?>Price</h2>
                            <p class="form-help" data-price-said><?= h($priceSaid) ?></p>
                        </div>
                    <?php endif; ?>
                    <?php // SOLD AS ONE THING, a course or a type that names `options` in
                          // `'without'`, it has no Options card, unless this entry
                          // has options already (`Variation::cardFor()`). ?>
                    <?php if (in_array('product', $archetypes, true) && !$sellsOriginal && !$courseAuthor
                        && \Cms\Commerce\Variation::cardFor((string) $contentType['key'], (int) ($copied['id'] ?? $id))): ?>
                        <?php // AFTER A REFUSED SAVE, THE ROWS AS TYPED — see
                              // `Variation::fromPost()`. Otherwise the stored ones. ?>
                        <?php $variants = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['variations_panel'])
                            ? \Cms\Commerce\Variation::fromPost(is_array($_POST['variations'] ?? null) ? $_POST['variations'] : [])
                            : ($copied !== null ? \Cms\Content\Copy::options((int) $copied['id'])
                                : ($isNew ? [] : \Cms\Commerce\Variation::forProduct($id))); ?>
                        <?php
                        // ── WHAT "MAKE OPTIONS" MAKES THEM FROM ─────────────────
                        // This type's option taxonomies — Size, Colour — each with
                        // every term in its own order. `entry-form.js` keeps the
                        // ones ticked on this product and adds a row for every
                        // combination not already here.
                        $optionSpec = [];
                        foreach (\Cms\Commerce\Variation::optionTaxonomies((string) $contentType['key']) as $taxKey => $tax) {
                            $optionSpec[] = [
                                'tax'   => (string) $taxKey,
                                'label' => (string) ($tax['label'] ?? $taxKey),
                                'terms' => array_map(static fn (array $t): array => [
                                    'id' => (int) $t['id'], 'name' => (string) $t['name'], 'slug' => (string) $t['slug'],
                                ], \Cms\Models\Term::allForTaxonomy((string) $taxKey)),
                            ];
                        }
                        ?>
                        <div class="form-card__section" data-variations-panel>
                            <h2 class="form-card__title">
                                <?= icon(\Cms\Ui\Sections::glyphFor('variants'), 'icon icon--sm') ?>Options
                            </h2>

                            <p class="form-help">
                                Sizes, colours, weights — anything this is sold in
                                more than one of. Leave it empty and the entry is
                                sold as one thing at the price above.
                                <strong>A blank price means the price above</strong>,
                                and its sale price too, so three sizes at the same
                                money need it typed once.
                            </p>

                            <?php if ($optionSpec !== []): ?>
                                <?php // MADE, NOT TYPED. A tee in five sizes and
                                      // three colours was fifteen rows typed one at
                                      // a time. Tick its sizes and colours where
                                      // they are filed, press this, and every
                                      // combination not already here is added. ?>
                                <div class="form-actions form-actions--bare">
                                    <button type="button" class="btn"
                                            data-options-make="<?= h((string) json_encode($optionSpec)) ?>">
                                        <?= icon('table-cells', 'icon icon--sm') ?>Make options from <?= h(implode(' × ', array_column($optionSpec, 'label'))) ?>
                                    </button>
                                </div>
                            <?php endif; ?>

                            <?php // `data-variations` NAMES THIS ONE. The
                                  // repeater hooks are shared with every
                                  // repeater FIELD on the form, so a selector
                                  // written as `[data-repeater]` finds whichever
                                  // comes first, and a script using it would act
                                  // on the wrong panel. ?>
                            <?php // ── THE PANEL ANNOUNCES ITSELF ───────────
                                  // "The owner removed every option" and "this
                                  // form has no options panel" arrive at the
                                  // server as the SAME POST — no `variations`
                                  // key at all — and they mean opposite things.
                                  // Treating the first as the second would leave
                                  // the variants in the database after the owner
                                  // deleted every row, on a save that reported
                                  // success; treating the second as the first
                                  // would wipe a product's options the moment
                                  // it was saved from a screen that never
                                  // showed them.
                                  //
                                  // One hidden input tells them apart. ?>
                            <input type="hidden" name="variations_panel" value="1">
                            <div class="repeater" data-repeater data-variations>
                                <div class="repeater__rows" data-repeater-rows>
                                    <?php foreach ($variants as $i => $v): ?>
                                        <?= variation_row($i, $v) ?>
                                    <?php endforeach; ?>
                                </div>

                                <div class="form-actions--bare">
                                    <button type="button" class="btn" data-repeater-add>Add an option</button>
                                </div>

                                <template data-repeater-template><?= variation_row('__ROW__', null) ?></template>
                            </div>

                            <?php // ── ONE VALUE INTO MANY ROWS ────────────────────
                                  // A price, a sale price, a count or a photo, into
                                  // every option or every option of one colour —
                                  // the photo for Navy set once rather than five
                                  // times. It fills the rows; Save keeps them.
                                  //
                                  // ITS LABELS ARE SHOWN, and read as the sentence
                                  // the row is: what to set, to what, on which. ?>
                            <div class="form-actions form-actions--bare options-bulk" data-options-bulk>
                                <label for="bulk-field">What to set</label>
                                <select class="select" id="bulk-field" data-bulk-field>
                                    <option value="price">Price</option>
                                    <option value="sale_price">Sale price</option>
                                    <option value="stock_qty">In stock</option>
                                    <option value="image_id">Photo</option>
                                </select>
                                <label for="bulk-value">to</label>
                                <input class="input" type="text" id="bulk-value" data-bulk-value
                                       inputmode="decimal" autocomplete="off">
                                <div class="options-bulk__photo" data-bulk-photo hidden>
                                    <?= \Cms\ContentType\FieldRenderer::renderImage('bulk_photo', null) ?>
                                </div>
                                <label for="bulk-scope">on</label>
                                <select class="select" id="bulk-scope" data-bulk-scope>
                                    <option value="">Every option</option>
                                    <?php foreach ($optionSpec as $spec): ?>
                                        <optgroup label="<?= h($spec['label']) ?>">
                                            <?php foreach ($spec['terms'] as $term): ?>
                                                <option value="<?= h($spec['tax'] . ':' . $term['id']) ?>"><?= h($term['name']) ?></option>
                                            <?php endforeach; ?>
                                        </optgroup>
                                    <?php endforeach; ?>
                                </select>
                                <button type="button" class="btn" data-bulk-apply>Set</button>
                            </div>

                            <p class="form-help">
                                Each option counts its own stock and can have its
                                own code, sale price and photo.
                            </p>
                        </div>
                    <?php endif; ?>

                    <?php // THE FORM'S FOOTER, and it is the card's LAST SECTION —
                          // the hairline above it is the section divider, so it is
                          // not a second rule floating 8px under the card's own
                          // bottom border. Full-size primary: a page's primary
                          // Save is never --sm. No glyph either; core.css §4
                          // ends with the reason. ?>
                    <?php // NO FOOTER. Cancel and Save are in the top bar; a
                          // second copy at the bottom of a full-height body
                          // field is two primary buttons on one screen. ?>

                </div>
            </div>

            <?php // ── EVERYTHING ABOUT IT ─────────────────────────────────
                  //
                  // Also ONE card, not five separately bordered boxes sharing no
                  // rhythm with the single tall card beside them — core.css §4
                  // has the reasoning. ?>
            <div class="form-aside">
                <div class="form-card">

                    <div class="form-card__section">
                        <div class="panel-head">
                            <?= panel_title('Visibility', 'visibility') ?>
                            <?php if (!$isNew): ?>
                                <?= Status::render(Status::forEntry($post)) ?>
                            <?php endif; ?>
                        </div>

                        <div class="field">
                            <label class="label" for="f-status">Status</label>
                            <select class="select" id="f-status" name="status" data-status-select>
                                <?php foreach (Status::labels() as $key => $statusLabel): ?>
                                    <?php if ($key === 'trash') { continue; /* trash has its own screen */ } ?>
                                    <option value="<?= h($key) ?>"<?= $status === $key ? ' selected' : '' ?>>
                                        <?= h($statusLabel) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <?php // EACH, as the public controller treats
                                  // it. Published: reachable. Unlisted:
                                  // reachable, and listed nowhere (`Post::live()`
                                  // asks for `published` alone). Private:
                                  // PostController 404s it unless `Auth::check()`
                                  // passes, which is any signed-in account and not
                                  // "staff only". Password: the same controller
                                  // asks for the password and remembers it for
                                  // the session. Sample: Published on a copy that
                                  // is not production and Private in production
                                  // (`Post::siteStatus()`). Hidden and Private are
                                  // one state — see `Ui\Status` and migration 043. ?>
                            <?php // ONE SENTENCE, THE CHOSEN STATUS'S: all six in one
                                  // paragraph ran twelve lines down the side column.
                                  // entry-form.js shows the one the select holds. ?>
                            <?php foreach ([
                                'published' => 'Published is reachable by anyone.',
                                'unlisted'  => 'Unlisted is read by anyone with its address but listed nowhere, and search engines are asked to leave it out. A menu it is already in keeps it.',
                                'private'   => 'Private makes the address 404 for everyone except a signed-in account, so you can read it back before it goes out.',
                                'password'  => 'Password asks any visitor for the password below, and leaves it out of lists, search, feeds and the sitemap.',
                                'members'   => 'Members opens it to members signed in, or to one course\'s members, and tells anyone else how to get in. It is left out of lists, search, feeds and the sitemap.',
                                'sample'    => 'Sample shows as Published only on a copy of the site that is not in production, to fill a layout before the real content exists; in production it is never shown, and System health lists it.',
                            ] as $statusKey => $statusHelp): ?>
                                <p class="form-help" data-status-help="<?= h($statusKey) ?>"<?= $status === $statusKey ? '' : ' hidden' ?>><?= h($statusHelp) ?></p>
                            <?php endforeach; ?>
                        </div>

                        <?php // Revealed by entry-form.js only for the one status
                              // that uses it, and DISABLED while hidden — a
                              // hidden-but-enabled input still posts, which would
                              // keep re-hashing a password nobody can see. ?>
                        <div class="field" data-password-field<?= $status === 'password' ? '' : ' hidden' ?>>
                            <label class="label" for="f-post-password">Password</label>
                            <input class="input" type="text" id="f-post-password" name="post_password"
                                   autocomplete="off"<?= $status === 'password' ? '' : ' disabled' ?>
                                   <?php // Empty means "keep the current one" on an
                                         // entry that already has a password, so the
                                         // box is not pre-filled with a hash and not
                                         // pre-filled with the password either.
                                         // A copy of one starts with the original's. ?>
                                   placeholder="<?= h(empty($start['password_hash']) ? '' : ($isNew ? 'The original\'s' : 'Unchanged')) ?>">
                        </div>

                        <?php // FOR MEMBERS: any member signed in, or one course's
                              // (`Members\Access::mayRead()`). Revealed by
                              // entry-form.js for that status alone, and disabled
                              // while hidden, as the password box is. ?>
                        <?php $membersCourse = (int) $val('members_course', (string) ($start['members_course_id'] ?? '')); ?>
                        <div class="field" data-members-field<?= $status === 'members' ? '' : ' hidden' ?>>
                            <label class="label" for="f-members-course">For</label>
                            <select class="select" id="f-members-course" name="members_course"<?= $status === 'members' ? '' : ' disabled' ?>>
                                <option value="">Any member signed in</option>
                                <?php foreach (\Cms\Content\Courses::all() as $membersFor): ?>
                                    <option value="<?= (int) $membersFor['id'] ?>"<?= $membersCourse === $membersFor['id'] ? ' selected' : '' ?>>Members of <?= h($membersFor['title']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <?php // UNLISTED: its address, to copy and give. ?>
                        <?php $unlistedNone = $hasPages ? 'Given here once it is saved.' : 'This type has no pages, so its entries have no address to give.'; ?>
                        <?php require ROOT_PATH . '/admin/templates/partials/unlisted-address.php'; ?>

                        <?php // ── WHEN IT GOES OUT ─────────────────────────────
                              // Publish now or schedule for later, as one
                              // native control — no picker to author, and
                              // a phone gets its own. Empty is "the moment it goes
                              // live"; a past date back-dates it; a future one
                              // holds it off the site (Post::live()) until then,
                              // with no job that has to run at that moment.
                              //
                              // The box speaks the SITE's time, not UTC and not
                              // the browser's: Dates::toInput()/fromInput() are
                              // the two conversions, and the help line names the
                              // zone because nothing else on the screen can.
                              //
                              // On a failed save the typed value comes back as
                              // typed — even an unreadable one, so the author can
                              // see what the error is about. ?>
                        <?php
                        $publishedLocal = (!$saved && isset($_POST['published_local']) && !is_array($_POST['published_local']))
                            ? (string) $_POST['published_local']
                            : Dates::toInput($isNew ? null : ($post['published_at'] ?? null));
                        ?>
                        <div class="field">
                            <label class="label" for="f-published">Publish date</label>
                            <input class="input" type="datetime-local" id="f-published" name="published_local"
                                   value="<?= h($publishedLocal) ?>">
                            <p class="form-help">
                                Empty means the moment it goes live; a later date holds it
                                back until then. Site time: <?= h(Dates::zone()->getName()) ?>.
                            </p>
                        </div>

                        <?php // ── WHEN IT COMES OFF ────────────────────────────
                              // The same control and the same two conversions.
                              // Empty keeps it on the site; a date takes it off
                              // then (Post::live()), as Private would, with
                              // nothing that has to run at that moment, and the
                              // chip says Ended. ?>
                        <?php
                        $unpublishLocal = (!$saved && isset($_POST['unpublish_local']) && !is_array($_POST['unpublish_local']))
                            ? (string) $_POST['unpublish_local']
                            : Dates::toInput($isNew ? null : ($post['unpublish_at'] ?? null));
                        ?>
                        <div class="field">
                            <label class="label" for="f-unpublish">Unpublish date</label>
                            <input class="input" type="datetime-local" id="f-unpublish" name="unpublish_local"
                                   value="<?= h($unpublishLocal) ?>">
                            <p class="form-help">
                                Empty keeps it on the site; a date takes it off then.
                            </p>
                        </div>
                    </div>

                    <?php // FIELDS PLACED BESIDE, by their group's Position (Side). ?>
                    <?php $drawFields('side'); ?>

                    <?php // AN ENTRY NOT ON THE SITE, SHARED BY A LINK
                          // (`Content\Share`): Private, a sample in production
                          // (`Post::siteStatus()`), its publish date still to
                          // come, or its unpublish date gone by. A live entry
                          // needs none, and a type with no address has nowhere
                          // to send anyone. ?>
                    <?php
                    $shareable = !$isNew && $viewUrl !== null
                        && (\Cms\Models\Post::siteStatus($post) === 'private' || \Cms\Models\Post::isScheduled($post) || \Cms\Models\Post::hasEnded($post));
                    ?>
                    <?php if ($shareable): ?>
                        <?php [$sharePart, $shareType, $shareId, $shareAdmin, $shareUrl] = ['panel', 'post', $id, $adminSlug . '/' . $id, (string) $viewUrl]; ?>
                        <?php require ROOT_PATH . '/admin/templates/partials/share-draft.php'; ?>
                    <?php endif; ?>

                    <?php if (!$isNew && !$courseAuthor): ?>
                        <?php [$trPart, $trTable, $trRow, $trAdmin] = ['panel', 'posts', $post, $adminSlug]; ?>
                        <?php require ROOT_PATH . '/admin/templates/partials/translation.php'; ?>
                    <?php endif; ?>

                    <?php // ── WHO WROTE IT ──────────────────────────────────
                          // An Author box, for an editor or admin; an author
                          // writes as themselves and is not offered it.
                          // The marker says the control was there (saveAuthor()).
                          // The options read as the byline will: display name,
                          // else username — User::displayName(), the same rule
                          // User::nameSql() applies in every query. ?>
                    <?php if ($authors !== null): ?>
                        <?php [$authorUsers, $authorChosen] = $authors; ?>
                        <div class="form-card__section">
                            <?= panel_title('Author', 'author') ?>
                            <input type="hidden" name="author_panel" value="1">
                            <div class="field">
                                <label class="label" for="f-author">Written by</label>
                                <select class="select" id="f-author" name="author_id">
                                    <?php foreach ($authorUsers as $authorUser): ?>
                                        <option value="<?= (int) $authorUser['id'] ?>"<?= $authorChosen === (int) $authorUser['id'] ? ' selected' : '' ?>><?= h(\Cms\Models\User::displayName($authorUser)) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="form-help">The byline shows the name set on their user profile.</p>
                            </div>
                        </div>
                    <?php endif; ?>

                    <?php // ── WHO IS CREDITED ON THIS COURSE (`Content\Credits`) ──
                          // An administrator's alone, so no one sets their own:
                          // each person's share of the course's sales, to two
                          // places, with Remove; one more credited at a time.
                          // A refused save keeps what was typed. The marker says
                          // the panel was there (`handleUpdate()`). ?>
                    <?php if (!$isNew && \Cms\Auth\Auth::hasRole('admin') && \Cms\Content\Courses::isCourseType((string) $contentType['key'])): ?>
                        <?php
                        $credited    = \Cms\Content\Credits::forCourse((int) $id);
                        $creditables = array_diff_key(\Cms\Content\Credits::people(), array_flip(array_column($credited, 'user_id')));
                        // WHAT WAS TYPED, only when the save was refused; once saved, the credits as they are.
                        $typed       = !empty($errors) ? $_POST : [];
                        $typedShares = is_array($typed['credit'] ?? null) ? $typed['credit'] : [];
                        $typedRemove = is_array($typed['credit_remove'] ?? null) ? $typed['credit_remove'] : [];
                        ?>
                        <div class="form-card__section" data-credits>
                            <?= panel_title('Credited', 'credits') ?>
                            <input type="hidden" name="credits_panel" value="1">
                            <?php foreach ($credited as $credit): ?>
                                <?php $who = (int) $credit['user_id']; ?>
                                <div class="field" data-credit-row="<?= $who ?>">
                                    <label class="label" for="f-credit-<?= $who ?>"><?= h($credit['name']) ?>, share %</label>
                                    <div class="input-row input-row--fit">
                                        <input class="input" type="text" inputmode="decimal" id="f-credit-<?= $who ?>" name="credit[<?= $who ?>]" maxlength="6" size="6"
                                               value="<?= h(is_string($typedShares[$who] ?? null) ? $typedShares[$who] : \Cms\Content\Credits::percent($credit['share_bp'])) ?>">
                                        <label class="check-list__row" for="f-credit-remove-<?= $who ?>">
                                            <input type="checkbox" id="f-credit-remove-<?= $who ?>" name="credit_remove[<?= $who ?>]" value="1"<?= isset($typedRemove[$who]) ? ' checked' : '' ?>>
                                            <span>Remove</span>
                                        </label>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                            <?php if ($creditables !== []): ?>
                                <div class="field">
                                    <label class="label" for="f-credit-add">Credit someone</label>
                                    <select class="select" id="f-credit-add" name="credit_add_user">
                                        <option value="">No one</option>
                                        <?php foreach ($creditables as $personId => $personName): ?>
                                            <option value="<?= (int) $personId ?>"<?= (int) ($typed['credit_add_user'] ?? 0) === (int) $personId ? ' selected' : '' ?>><?= h($personName) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="field">
                                    <label class="label" for="f-credit-add-share">Their share, %</label>
                                    <input class="input" type="text" inputmode="decimal" id="f-credit-add-share" name="credit_add_share" maxlength="6" size="6"
                                           value="<?= h(is_string($typed['credit_add_share'] ?? null) ? $typed['credit_add_share'] : '') ?>">
                                </div>
                            <?php endif; ?>
                            <p class="form-help">A share of this course's sales, paid less refunded and rounded down to the cent, as Sales by person reports it; shares need not add to 100. A Course author credited here edits this course, its modules and lessons.</p>
                        </div>
                    <?php endif; ?>

                    <?php // ── WHICH ONE DOES THIS BELONG TO? ────────────────
                          // Only for a type that DECLARES a parent (migration
                          // 047), so most entry screens never see it. The
                          // declaration is what gives this control a list:
                          // without it the only honest option set is every entry
                          // of every type, which on a real site is a thousand-row
                          // select and not a control. ?>
                    <?php if ($parentType !== null): ?>
                        <div class="form-card__section">
                            <?= panel_title('Belongs to', 'parent') ?>
                            <?php // THE MARKER. A "Nothing" selection and an
                                  // absent control post the same empty value and
                                  // mean opposite things — deliberately detaching
                                  // an entry, and a type that has no parent at
                                  // all. `saveParent()` reads this to tell them
                                  // apart, the same marker the options panel
                                  // uses, for the same reason. ?>
                            <input type="hidden" name="parent_panel" value="1">
                            <div class="field">
                                <label class="label" for="f-parent"><?= h((string) $parentType['label_single']) ?></label>
                                <?php // A LONG LIST IS SEARCHED AS ONE TYPES: the words
                                      // narrow the list below to the entries whose
                                      // names hold them, the first chosen
                                      // (entry-form.js). The list is still what posts. ?>
                                <?php if (count($parentOptions) > 10): ?>
                                    <input class="input" type="search" data-parent-find aria-controls="f-parent" autocomplete="off"
                                           aria-label="Find <?= h(strtolower((string) $parentType['label_single'])) ?>"
                                           placeholder="Find <?= h(strtolower((string) $parentType['label_single'])) ?>">
                                <?php endif; ?>
                                <select class="select" id="f-parent" name="parent_id">
                                    <?php // NAMED, never a blank row: an empty
                                          // line cannot say whether this belongs
                                          // to nothing or whether there is
                                          // nothing for it to belong to. ?>
                                    <option value="0"><?= $parentOptions === []
                                        ? h('No ' . strtolower((string) $parentType['label']) . ' yet')
                                        : 'Nothing yet' ?></option>
                                    <?php foreach ($parentOptions as $option): ?>
                                        <option value="<?= (int) $option['id'] ?>"
                                            <?= $parentId === (int) $option['id'] ? ' selected' : '' ?>>
                                            <?= h((string) ($option['label'] ?? $option['title'])) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="form-help">
                                    <?php // AND WHAT IT DOES NOT DO. "Belongs to"
                                          // reads like it should change the
                                          // address; saying so here is cheaper
                                          // than the support call when it does
                                          // not. ?>
                                    Named on this entry's row in the
                                    <?= h(strtolower((string) $contentType['label'])) ?> list.
                                    Its own address does not change.
                                </p>
                            </div>
                        </div>
                    <?php endif; ?>

                    <?php if ($handOrdered): ?>
                        <div class="form-card__section">
                            <?= panel_title('Position', 'order') ?>
                            <div class="field">
                                <label class="label" for="f-menu-order">Order</label>
                                <input class="input" type="number" id="f-menu-order" name="menu_order"
                                       value="<?= h($val('menu_order')) ?>"
                                       min="0" step="1"
                                       placeholder="<?= h($isNew ? 'Last' : '') ?>">
                                <?php // What the number DOES, in the terms the author
                                      // will see it act — the same sentence the Pages
                                      // form uses, because it is the same column doing
                                      // the same job. ?>
                                <p class="form-help">
                                    Lower numbers come first on <?= h((string) $contentType['label']) ?>.
                                    Leave empty on a new one and it goes last.
                                </p>
                            </div>
                        </div>
                    <?php endif; ?>

                    <?php if (in_array('thumbnail', $supports, true)): ?>
                        <div class="form-card__section">
                            <?= panel_title('Featured image', 'media') ?>
                            <div class="field">
                                <?= FieldRenderer::renderImage('featured_image_id', $featuredImageId) ?>
                                <?php // NO HINT. PostController::show uses the
                                      // featured image as the og:image fallback,
                                      // and Sitemap::contentType emits it as
                                      // <image>. A control that works does not
                                      // need a note saying so. ?>
                            </div>
                        </div>
                    <?php endif; ?>

                    <?php if ($cptTaxonomies !== []): ?>
                        <?php // The taxonomies the REGISTRY says are attached to this
                              // type — not a query against the taxonomies table:
                              // anything answering "what exists in this install?"
                              // asks the Registry. ?>
                        <?php foreach ($cptTaxonomies as $taxKey => $tax): ?>
                            <?php
                            $assigned = array_map(
                                static fn (array $t): int => (int) $t['id'],
                                $assignedTerms[$taxKey] ?? []
                            );
                            // A failed submit re-renders with what was ticked.
                            if (isset($_POST['taxonomy_' . $taxKey]) && is_array($_POST['taxonomy_' . $taxKey])) {
                                $assigned = array_map('intval', $_POST['taxonomy_' . $taxKey]);
                            }
                            $hierarchical = !empty($tax['hierarchical']);
                            ?>
                            <div class="form-card__section">
                                <?= panel_title((string) $tax['label'], 'taxonomies') ?>
                                <?php // Category style is a checkbox tree; tag style
                                      // is a chip-picker. TaxonomyRegistry's own
                                      // docblock draws that line. ?>
                                <?= $hierarchical
                                    ? TermRenderer::checkboxTree(Term::treeForTaxonomy((string) $taxKey), $assigned, (string) $taxKey, (string) $contentType['key'])
                                    : TermRenderer::tagPicker(Term::allForTaxonomy((string) $taxKey), $assigned, (string) $taxKey, (string) $tax['label_single']) ?>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>

                    <?php // PUBLISHED ELSEWHERE (`Post::offsite()`): a piece whose
                          // original is on another site, such as a post on
                          // Substack. Its cards, the front page, search, the feed,
                          // a menu item and a relationship field link to the
                          // original, its own address answers 301 to it, and the
                          // sitemap and the static copy leave it out. Only for a
                          // type whose entries have pages, since the original
                          // stands in for its page. A failed save shows what was
                          // typed; otherwise what the entry holds. ?>
                    <?php if ($hasPages):
                        $offsiteUrl    = array_key_exists('offsite_url', $_POST) ? (is_scalar($_POST['offsite_url']) ? trim((string) $_POST['offsite_url']) : '') : (string) ($meta['_offsite_url'] ?? '');
                        $offsiteSource = array_key_exists('offsite_source', $_POST) ? (is_scalar($_POST['offsite_source']) ? trim((string) $_POST['offsite_source']) : '') : (string) ($meta['_offsite_source'] ?? '');
                        ?>
                    <div class="form-card__section">
                        <?= panel_title('Published elsewhere', 'offsite') ?>
                        <div class="field">
                            <label class="label" for="f-offsite-url">Address of the original</label>
                            <input class="input" type="url" id="f-offsite-url" name="offsite_url"
                                   value="<?= h($offsiteUrl) ?>" placeholder="https://"
                                   maxlength="2000" autocomplete="off" spellcheck="false">
                            <p class="form-help">
                                For a piece published on another site, such as Substack. Its
                                card and links open the original in a new tab, and this
                                <?= h(strtolower($labelSingle)) ?>'s own address goes there
                                too. Leave empty for a page on this site.
                            </p>
                        </div>
                        <div class="field">
                            <label class="label" for="f-offsite-source">Published on</label>
                            <?php // ITS PLACEHOLDER IS WHAT THE CARD WILL SAY when
                                  // it is left empty: the address's own name. ?>
                            <input class="input" type="text" id="f-offsite-source" name="offsite_source"
                                   value="<?= h($offsiteSource) ?>" maxlength="80"
                                   placeholder="<?= h(\Cms\Models\Post::isOffsiteUrl($offsiteUrl) ? \Cms\Models\Post::offsiteHost($offsiteUrl) : '') ?>">
                            <p class="form-help">
                                The site's name, shown on its card. Leave empty to use the
                                address's own, such as substack.com.
                            </p>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php // NO SEARCH ENGINES PANEL for a type whose entries have
                          // no pages: there is no page for an engine to show, and
                          // the save leaves its stored values alone. Nor for a
                          // role the type does not show it to (`StaffView`). ?>
                    <?php if ($hasPages && \Cms\ContentType\StaffView::panel((string) $contentType['key'], 'seo')): ?>
                    <div class="form-card__section">
                        <?= panel_title('Search engines', 'seo') ?>

                        <?php // GUIDANCE. "Title" inside a card called "Search
                              // engines" does not tell a site owner that it
                              // overrides the browser tab, or how long it should
                              // be before a search engine truncates it. That is a
                              // fact you can only learn by being told. ?>
                        <?php // PILLS (`variable-editor.js`), the same editor as
                              // Settings → SEO's patterns. The title box STARTS
                              // FROM the Entries pattern; saved still saying
                              // exactly that, it is stored as none and goes on
                              // following the pattern (`Head::ownTitle()`).
                              //
                              // NO maxlength ON EITHER: it would count the stored
                              // text, in which `{site_name}` is eleven characters
                              // whatever the site is called. ?>
                        <?php $ownTitle = trim((string) ($_POST['seo_title'] ?? $seoTitle ?? '')); ?>
                        <div class="field" <?= VariableEditor::attrs('content_type') ?>>
                            <label class="label" for="f-seo-title">Title</label>
                            <input class="input" type="text" id="f-seo-title" name="seo_title"
                                   value="<?= h($ownTitle !== '' ? $ownTitle : Head::titlePattern('content_type')) ?>">
                            <p class="form-help">
                                The browser tab and search result heading. Starts as the Entries
                                pattern (Settings → SEO); change it and this
                                <?= h(strtolower($labelSingle)) ?> keeps its own. Around 50–60
                                characters.
                            </p>
                        </div>

                        <div class="field" <?= VariableEditor::attrs('content_type') ?>>
                            <label class="label" for="f-meta-description">Description</label>
                            <textarea class="textarea" id="f-meta-description" name="meta_description"
                                      rows="3"
                                      placeholder="A sentence describing this <?= h(strtolower($labelSingle)) ?>."><?= h((string) ($_POST['meta_description'] ?? $metaDescription ?? '')) ?></textarea>
                            <p class="form-help">
                                The grey text under the heading in search results.
                                Around 120–155 characters.<?php if (in_array('excerpt', $supports, true)): ?>
                                Leave blank to use the excerpt.<?php endif; ?>
                            </p>
                        </div>

                        <?php
                        // ── ROBOTS AND SOCIAL IMAGE ───────────────────────────
                        // `PostController` reads `_seo_robots` and `_og_image`
                        // for the page it serves; this is where an owner writes
                        // them: a per-entry "Allow search engines to show this
                        // in search results?" and a Social image, on the panel
                        // that already holds the title and description.
                        //
                        // A failed save shows what was chosen; otherwise the
                        // entry's own value. `$meta` is set on every path that
                        // renders this form.
                        $seoIndex  = array_key_exists('seo_index', $_POST)
                            ? (string) $_POST['seo_index'] !== '0'
                            : !str_contains((string) ($meta['_seo_robots'] ?? ''), 'noindex');
                        $ogImageId = array_key_exists('og_image_id', $_POST)
                            ? (int) $_POST['og_image_id']
                            : (ctype_digit((string) ($meta['_og_image'] ?? '')) ? (int) $meta['_og_image'] : 0);
                        ?>
                        <div class="field">
                            <label class="label" for="f-seo-index">Show in search results</label>
                            <select class="select" id="f-seo-index" name="seo_index">
                                <option value="1"<?= $seoIndex ? ' selected' : '' ?>>Yes</option>
                                <option value="0"<?= $seoIndex ? '' : ' selected' ?>>No</option>
                            </select>
                            <?php // WHAT "NO" DOES, and only that: the page says
                                  // `noindex` (PostController) and the sitemap leaves
                                  // it out (Sitemap::contentType()). It stays on the
                                  // site, in its lists, at its address. ?>
                            <p class="form-help">
                                No asks search engines to leave it out, and takes it
                                out of the sitemap. It stays on the site and in its lists.
                            </p>
                        </div>

                        <div class="field">
                            <span class="label">Social image</span>
                            <?= FieldRenderer::renderImage('og_image_id', $ogImageId, false) ?>
                            <?php // The order PostController uses: this, then the
                                  // featured image, then the site's own image from
                                  // Settings → SEO (SEO\Head). ?>
                            <p class="form-help">
                                Shown when the page is shared. Leave empty to use the
                                featured image, or without one the Sharing image
                                from Settings → SEO.
                            </p>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php if (!$isNew && $revisions !== []): ?>
                        <?php // A LIST OF ROWS, the same vocabulary as every other
                              // list in the admin, so restoring a version reads like
                              // the operation it is. Each row is its own POST — a
                              // restore is a write, so it cannot be a link.
                              //
                              // --bleed pulls the rows out to the card's own edges:
                              // a bordered list inset inside a padded section is
                              // padding within padding. It reads var(--form-pad), so
                              // it cannot drift from
                              // the padding it is cancelling. ?>
                        <div class="form-card__section">
                            <?= panel_title('History', 'history') ?>
                            <div class="list list--bleed">
                                <?php foreach (array_slice($revisions, 0, 5) as $revision): ?>
                                    <div class="list__row">
                                        <div class="entry-list__main">
                                            <div class="list__row-title"><?= h((string) $revision['title']) ?></div>
                                            <div class="list__row-sub">
                                                <time datetime="<?= h(date('c', strtotime((string) $revision['created_at']))) ?>">
                                                    <?= h(Dates::stamp((string) $revision['created_at'])) ?>
                                                </time>
                                            </div>
                                        </div>
                                        <div class="list__row-actions">
                                            <?php // `form=` and NOT a nested <form>. See the note
                                                  // where these forms are emitted, below. ?>
                                            <button type="submit" class="btn btn--sm"
                                                    form="restore-<?= (int) $revision['id'] ?>">Restore</button>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>


                    <?php if (!$isNew && !$courseAuthor): ?>
                        <?php // A PLAIN TEXT LINK at the foot of the panel, not a
                              // red-bordered card with an outline button. A
                              // destructive TRIGGER does not shout — the confirm
                              // dialog it opens IS the alert surface, and a
                              // low-emphasis destructive action is a plain
                              // `.link .link--xs` with no colour at all.
                              //
                              // INSIDE the panel, as its last section, not floating
                              // under the card with nothing containing it. ?>
                        <div class="form-card__section form-aside__danger">
                        <button type="submit" class="link link--xs" form="trash-entry">Move to trash</button>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

        </div>
    </form>

    <?php // ── EVERY OTHER WRITE ON THIS SCREEN, OUTSIDE THE SAVE FORM ──────
          //
          // HTML HAS NO NESTED FORMS. Writing `<form action=".../trash">` inside
          // the save form does not produce a nested form — the parser DISCARDS
          // the inner tag, and its button becomes a submit button of the OUTER
          // one. So a nested "Move to trash" would quietly SAVE the entry
          // instead of trashing it: HTTP 302, a success flash, and the entry
          // still sitting in the list. Nothing looks broken.
          //
          // `form=` is the mechanism that actually exists for this: the button
          // stays where it belongs in the layout and submits a form declared
          // anywhere in the document. ?>
    <?php if (!$isNew): ?>
        <form id="trash-entry" method="post"
              action="<?= h(Url::admin($adminSlug . '/' . $id . '/trash')) ?>" hidden>
            <?= Csrf::field() ?>
        </form>
        <?php if (!$courseAuthor): ?>
            <?php $trPart = 'forms'; ?>
            <?php require ROOT_PATH . '/admin/templates/partials/translation.php'; ?>
        <?php endif; ?>
        <?php if (!empty($shareable)): ?>
            <?php $sharePart = 'forms'; ?>
            <?php require ROOT_PATH . '/admin/templates/partials/share-draft.php'; ?>
        <?php endif; ?>

        <?php if (\Cms\Rentals\Item::isType((string) $contentType['key'])): ?>
            <?= \Cms\Rentals\Units::serviceForms((int) $id) ?>
        <?php endif; ?>

        <?php foreach (array_slice($revisions, 0, 5) as $revision): ?>
            <form id="restore-<?= (int) $revision['id'] ?>" method="post"
                  action="<?= h(Url::admin('revisions/' . (int) $revision['id'] . '/restore')) ?>" hidden>
                <?= Csrf::field() ?>
            </form>
        <?php endforeach; ?>
    <?php endif; ?>

</div>

<?php // Emitted by the SCREEN, inside $pageContent, which the layout prints
      // above its own scripts — so CMS (admin.js, in <head>) is already there. ?>
<?php // CONDITIONAL LOGIC ON THE ENTRY FORM. `FieldRenderer::wrap()` puts the
      // rule set on each `.field` as `data-logic`; this binds the same engine the
      // public form uses. `prefix` is `field_` because that is the convention
      // `FieldRenderer` names its controls with, while a rule stored in the field
      // group editor names the field's own key — the engine reconciles the two so
      // neither has to know about the other.
      //
      // The server re-evaluates every rule in `validateAndSanitize()` regardless.
      // This is here so the form REACTS, not so it is correct. ?>
<script src="<?= h(Asset::admin('js/logic.js')) ?>"></script>
<script src="<?= h(Asset::admin('js/permalink.js')) ?>"></script>
<script src="<?= h(Asset::admin('js/entry-form.js')) ?>"></script>
<?php // The Search engines panel's pills: the template once, reorder.js for the
      // drag's mirror and line, then the editor. ?>
<?= VariableEditor::template() ?>
<script src="<?= h(Asset::admin('js/reorder.js')) ?>"></script>
<script src="<?= h(Asset::admin('js/variable-editor.js')) ?>" defer></script>
<?php if (FieldRenderer::drewGallery()): ?>
    <?php // A GALLERY FIELD'S TILES are the Galleries screen's: its script, after
          // reorder.js, and the public gallery's own stylesheet, which lays them out. ?>
    <link rel="stylesheet" href="<?= h(Asset::site('assets/css/gallery.css')) ?>">
    <script src="<?= h(Asset::admin('js/gallery-images.js')) ?>"></script>
<?php endif; ?>
<?php if (!$isNew && \Cms\ContentType\Children::forType((string) $contentType['key']) !== []): ?>
    <?php // ITS CHILDREN'S ROWS, after reorder.js and the gallery's script,
          // which a row's gallery and its grip use, and the dialog a row's
          // Trash asks in. ?>
    <script src="<?= h(Asset::admin('js/confirm.js')) ?>"></script>
    <script src="<?= h(Asset::admin('js/child-rows.js')) ?>"></script>
<?php endif; ?>
<script>
(function () {
    var form = document.querySelector('.editor-form');
    if (form && window.Logic) { Logic.bind(form, {prefix: 'field_'}); }
}());
</script>
<?php // WITHOUT THIS THE TEXTAREA IS JUST A TEXTAREA — which is the
      // documented degraded state, not a fault. Linked on the screens that
      // have a `[data-editor]` box and nowhere else. ?>
<?= \Cms\Ui\Editor::iconTemplate() ?>
<script src="<?= h(\Cms\Helpers\Asset::admin('js/editor.js')) ?>" defer></script>
<?php // AFTER editor.js, deferred too, so the editor has bound its box before
      // this reads the writing (`Ui\KeepWriting`). ?>
<script src="<?= h(\Cms\Helpers\Asset::admin('js/keep-writing.js')) ?>" defer></script>
<?php
$pageContent = ob_get_clean();
require ROOT_PATH . '/admin/templates/layout.php';
