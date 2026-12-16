<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="docs/brand/soba-lockup-color-on-dark.svg">
    <img src="docs/brand/soba-lockup-color-on-light.svg" alt="Soba, content management system" width="440">
  </picture>
</p>

A self-hosted content management system written from scratch in PHP. Its website is [sobacms.com](https://sobacms.com).

It does what a typical WordPress site needs a dozen plugins for (custom content types, forms, a shop, SEO, a second language, backups and sign-in security) in one codebase, with no plugins, no framework and no build step. It runs on ordinary shared hosting, and a site owner who isn't technical can keep their own site up to date.

## Highlights

- **Built in, not bolted on.** Content types, forms, a shop, SEO, media, menus and translations are one system with one admin.
- **No third-party code at runtime.** Nothing loads from anyone else's servers unless the owner adds an embed or Google's tags. The two libraries it uses, FastRoute and PHPMailer, are included.
- **Safe updates.** Every update backs up the database and the files it replaces, refuses to overwrite files the site has changed, and rolls itself back if anything fails.
- **Modest requirements.** PHP 8.2 or later and MySQL or MariaDB. A static copy of the site runs where there is no PHP at all.

## Screenshots

Screens from an example site, with made-up content, in Carton, the default admin theme.

<p>
  <img src="docs/screenshots/01-dashboard.png" width="49%" alt="The dashboard: one unread form submission, this month's sales and how many of each kind of content there are">
  <img src="docs/screenshots/02-page-editor.png" width="49%" alt="Writing a page: the editor with its toolbar, and the page's status, placement and translation beside it">
</p>
<p>
  <img src="docs/screenshots/03-entries.png" width="49%" alt="The entries of a content type, Events, on its Upcoming tab: each event's start date and time and its category, with the list's filters and bulk actions">
  <img src="docs/screenshots/04-content-type.png" width="49%" alt="A content type of your own: its names, its addresses, how an untitled entry is titled and addressed, and what its entry form holds">
</p>
<p>
  <img src="docs/screenshots/05-form-builder.png" width="49%" alt="The form builder: a contact form's three fields, with the field types to add beside them">
  <img src="docs/screenshots/06-inbox.png" width="49%" alt="Form submissions: every form's messages in one inbox, one of them unread">
</p>
<p>
  <img src="docs/screenshots/07-shop-orders.png" width="49%" alt="The shop's orders: seven orders, six paid and one waiting for a bank transfer">
  <img src="docs/screenshots/08-media-library.png" width="49%" alt="The media library: sixteen pictures, stored as WebP">
</p>
<p>
  <img src="docs/screenshots/09-translation.png" width="49%" alt="A page in the second language: the French version of the About page, linked to its original">
  <img src="docs/screenshots/10-seo.png" width="49%" alt="Search settings: the home page's title built from variables, and a field for its description">
</p>
<p>
  <img src="docs/screenshots/11-security.png" width="49%" alt="Security at a glance: sign-ins, a failed attempt, a lockout, and each protection and whether it is on">
  <img src="docs/screenshots/13-phone-dashboard.png" width="24%" alt="The dashboard on a phone">
  <img src="docs/screenshots/12-sign-in.png" width="24%" alt="The sign-in page">
</p>

## Features

- **Content:** custom content types and fields, categories and tags with fields of their own, parent and child entries, announcements shown as a banner, a pop-up or a slide-in between their dates, menus, revisions and undo, entries anyone with the address can read and listed nowhere, and Markdown import.
- **Two languages:** each page and entry can have a translation at the same address under a language prefix (`/fr/about`), with its own menus, search and sitemap. French ships with English.
- **Media:** a library with folders, images stored as WebP in responsive sizes, file fields for PDFs and Office files, uploads of any size the site allows, many at once, a phone's HEIC photos taken as JPEG, galleries, and embeds from YouTube, Vimeo, X, Instagram, Facebook, Google Maps, Calendly, Brevo and Kit.
- **Forms:** a form builder with multi-page forms, conditional fields, repeaters, uploads, ratings and appointments, plus a submissions inbox, spam filtering, a Captcha field that asks the built-in question, hCaptcha or reCAPTCHA, or nothing, and a record of every email sent.
- **Mail:** sent through the server, an SMTP server or Brevo, with a test email that says what went wrong when one fails.
- **Members:** visitors make an account, sign in, choose a new password from an emailed link, change their details and delete the account, kept apart from the admin's users in every way and under the admin sign-in's limits; the admin lists, adds and suspends members and lifts a lock.
- **Shop:** products with variants, tax by province or state, delivery and pickup, discount codes, orders, refunds and exchanges, a screen for each customer who has ordered, rented or booked with a download of what is kept about them and an erase, invoices and receipts that give each tax registration number, stock tracking, back-in-stock lists, sales and tax reports, product feeds for Google and Meta, and an API with webhooks. Payment is by card on Stripe's own page, bank transfer, cheque or on delivery.
- **Bookings:** offerings booked by the time from a schedule of seasons and changes, through the shop's basket and checkout, with a calendar, a day sheet, bookings made in the admin under the same rules, a message to everyone booked, requests confirmed from an email, and reminders.
- **Rentals:** items rented by the day, the week or the month with deposits held on the card, paid online or reserved and paid in person, through the shop's basket and checkout, which asks the renter's questions, street address, pickup time and jobsite as the site chooses, with documents signed in the checkout and kept as PDFs, check-out and check-in from a phone with an agreement written each way, a calendar of every item over its units, a day sheet, and rentals made in the admin under the same rules.
- **SEO and analytics:** titles and descriptions with variables, structured data, a sitemap, redirects, and Google Analytics, Tag Manager and Search Console by ID.
- **Business details:** name, phone numbers, hours, location and service areas, entered once and used everywhere: page text, search titles and descriptions, and structured data.
- **Security:** roles, passkeys, two-step and passwordless sign-in, temporary access, a movable sign-in page, lockouts, an audit log, and a check of the CMS's own files.
- **Operations:** scheduled backups, updates with rollback, a static copy of the whole site, WordPress import, and modules that can be switched off.

## Requirements

- PHP 8.2 or later, with the PDO MySQL, mbstring, DOM and fileinfo extensions. Two-step sign-in and passkeys also need OpenSSL, mail through Brevo and card payments need curl, and a shop's webhooks need `allow_url_fopen`. Passkeys need the site on https. Imagick, when present, is used for WebP.
- MySQL 8.0 or 8.4, or MariaDB
- Apache with `mod_rewrite` (the rules are in `www/.htaccess`), or a server that sends every request that is not a file to `www/index.php`

The two PHP libraries the CMS uses, FastRoute and PHPMailer, are included in `admin/vendor/`. There is no Composer step.

## Installing

This repository is an installation: `admin/` holds the code and its configuration, and `www/` is the web server's document root.

1. Copy `admin/` and `www/` to the server, and point the document root at `www/`.
2. Create a database, and a user that may use it, in your host's control panel.
3. Open the site's address. It asks for the database, then the Site title and your own account, and writes `admin/config/config.php` with a long random `app_secret` of its own. Where the server will not let it write that file, it shows the text to save there yourself.
4. Sign in with the account you chose. The site starts with a Posts type, a first post and an About page, each edited or deleted like anything else.

Finish the set-up as soon as the files are on the server: until it is done, the first person to open the site's address can set it up.

Only a site that has never been set up opens that set-up. One that has run with a `config.php` and loses it answers with an error instead, so nobody else can point it at a database of theirs; put its `config.php` back.

From the command line instead: copy `admin/config/config.example.php` to `admin/config/config.php` and fill it in (the site's address, the database, a long random `app_secret`, and `'app_env' => 'production'` for a live site), then run `php admin/bin/migrate.php run --admin-user=<your name> --admin-email=<your address>`. It prints the password for the first sign-in, once, with the address of the sign-in page. Sign in there with that name and password. The name and address follow the browser set-up's rules, and a name every script tries first, such as `admin`, is refused. Without the two options the first account is named `admin`, and the CMS asks for a name and password of your own at the first sign-in. A site that keeps its own router (below) is installed this way.

If that password is lost before anyone signs in, `php admin/bin/security.php password <name>` prints a new one. The same command is the way back in for any account whose owner cannot sign in.

To move the sign-in page away from `/admin/login`, use Security → Login protection: type an address of your own, or press Randomize.

`php admin/bin/config.php set <key> <value>` changes one setting in `config.php` and keeps the rest of the file as it is, its comments included; `get` reads one and `unset` takes one out. The file is replaced only once the changed copy has been read back and found right.

A shop's unpaid orders are cancelled after the days Settings → Shop allows, and their customers reminded the day before, checked on visits at most every ten minutes. Where the host has cron, `php admin/bin/run-due.php` runs the same check on a timetable, so it happens on time on a quiet site.

Tools → Backups makes a backup of the database and the uploads every day or every week, or now, and keeps the newest few in `admin/backups/`. To keep a copy of each off the server as well, name S3-compatible storage (Amazon S3, Backblaze B2, Wasabi and the like) in config.php's `backup_copy`, as `config.example.php` shows: each finished backup is copied there, a large one in parts over the next visits or cron runs, and the newest few are kept there, its `keep` or Tools → Backups' own number. Tools → Backups and System health say how each copy went. `config.php` is never in a backup, so keep a copy of it apart from them.

Before a site goes live, Tools → System health says what changes when `app_env` becomes production. On a copy that is not production it lists the accounts that will be asked for a new password or to set up two-step sign-in, Google's tags that will start sending, and how mail will go out. In production it warns of what a live site should not be left with: an administrator who never signed in, an account still on its first or a one-time password, two-step sign-in the policy requires and an account has not set up, temporary access still running, mail that cannot go or did not, no From address, backups older than their timetable, no cron run of `run-due.php` in the last day, backups kept only on the server, requests through a proxy `trusted_proxies` does not name, links still naming an address the site ran at before (Replace makes each the site's own, and every page and entry it changes keeps a revision from before), Business details typed out instead of their shortcode or variable, and sample entries. `php admin/bin/health.php` prints the same and exits 1 while anything needs attention, so a launch can rest on one command.

## Updating

Each release is published on this repository's Releases page with an install package and an update package. To update a site, put the update package in the site's root and unpack it. It lands in `admin/updates/incoming/<version>/` and overwrites nothing:

```
tar -xzf soba-standalone-<version>-update.tar.gz --keep-old-files
php admin/updates/incoming/<version>/admin/bin/update.php check
php admin/updates/incoming/<version>/admin/bin/update.php apply
```

`check` says what will change and names any file the site has changed itself. `apply` backs up, updates, runs the release's migrations, and rolls everything back if a step fails.

Images added to the library before an update get their smaller widths from `php admin/bin/media-sizes.php`.

A library whose files were imported before imports kept their dates has them all dated the day they came in. `php admin/bin/media-dates.php` puts them back: `list` shows each file's dates, `set` changes them for a range of files, and `taken` reads each photo's date from the original files it was imported from.

Files a site already has under its web root, such as `/img/blog/x.jpg`, join the library where they are with `php admin/bin/media-site-files.php add`, followed by the files or a folder. Nothing is copied, moved or re-encoded, so each keeps its address, and its narrower copies beside it (`x-480.jpg`, `x-768.jpg`) are its widths. Editors then choose them like any other picture; removing one from the library leaves the file. `list` names them.

## A static copy

Tools → Static copy makes a copy of the site that needs no CMS, as one file to download: what is in it goes at the root of the address it was made for. The same from the command line, and from there on a host that does not let the admin start PHP:

```
php admin/bin/export-static.php https://www.example.com [--anywhere] [--no-php] [--instead="Email us at hello@example.com"]
```

- The copy's forms are sent by `forms/send.php`, which needs PHP 8.2 or later with mbstring and fileinfo, and its `forms/data/` folder writable. It mails each answer through the host's own mail program, with the visitor's files attached; `forms/config/config.php` takes an SMTP server's password instead.
- `--anywhere` ("Links that work anywhere" on the screen) makes every link relative, a page's naming its file (`news/index.html`), so the copy works at any address and opened from a folder with no web server, search included; its canonicals and sitemap still name the address given. Opened from a folder, a form shows the words given for it.
- For a host without PHP, `--no-php` (the tick-box on the screen) puts the words given in each form's place. They also stand in for a form the copy cannot send anywhere: one that books appointments, or names nobody to send to.
- A page behind a password is left out, and so are the basket, the checkout and customers' accounts: the shop's products are a catalogue.
- `.htaccess` carries the redirects and the not-found page for Apache; every host gets a page at each old address that sends the visitor on.
- What the copy could not take is listed when it is made.

## Beside a site that keeps its own router

A site may keep its own `www/index.php` and run the CMS beside it. Install from the release's router package (`soba-router-<version>-install.tar.gz`), whose front controller is `www/cms.php`, and have the site's router ask the CMS first:

```php
require __DIR__ . '/../admin/vendor/autoload.php';
if (\Cms\Site\Front::owns($_SERVER['REQUEST_URI'] ?? '/')) {
    require __DIR__ . '/cms.php';
    exit;
}
```

`owns()` answers for the admin, the API, private files, form posts, the sign-in page wherever it has moved, and every Content Type and taxonomy published at an address, under the second language's prefix too for those it translates. The site declares its own first segments in `admin/config/site-addresses.php`. Such a site updates from the release's router update package (`soba-router-<version>-update.tar.gz`), the same way.

On Apache 2.4 with PHP-FPM, a plain `Header set` in the site's `.htaccess` sends a second copy of a header beside the CMS's own: two `X-Content-Type-Options` on every answer of the CMS's, and on the admin a second `X-Frame-Options` and `Referrer-Policy` beside its `DENY` and `same-origin`. Set each header only where the answer has none:

```apache
Header set X-Content-Type-Options "nosniff" "expr=-z resp('X-Content-Type-Options')"
Header set X-Frame-Options "SAMEORIGIN" "expr=-z resp('X-Frame-Options')"
Header set Referrer-Policy "strict-origin-when-cross-origin" "expr=-z resp('Referrer-Policy')"
```

`Header always setifempty` stops the second copy too, but it moves those headers ahead of the others and adds them to Apache's own redirects and error pages.

`mod_expires` gives every successful answer that has no `Expires` header a `Cache-Control: max-age` and an `Expires` of its own, whatever `Cache-Control` the answer already has. The CMS sends an `Expires` with each of its cache headers, which `mod_expires` leaves alone, so a site with `ExpiresActive On` needs nothing more. 0.8.0 sent no `Expires`, so its answers carried two `Cache-Control` headers: a form's token said `no-store` and a day's `max-age` at once. A site still on 0.8.0 switches `mod_expires` off for the CMS's own answers:

```apache
<IfModule mod_expires.c>
    <If "%{REQUEST_FILENAME} =~ m#/index\.php$# && %{THE_REQUEST} =~ m#^[A-Z]+ /(admin|api/v1|files|forms|assets/theme)([/? ]|$)#">
        ExpiresActive Off
    </If>
</IfModule>
```

`THE_REQUEST` is the address as it was asked for, before the site's rewrite to `index.php`, and the test of `REQUEST_FILENAME` leaves the CMS's real files, under `/admin/assets/` and `/assets/`, to the site's own caching. A site whose front controller is not `/index.php` changes both. Releases after 0.8.0 do not need the block.

A site's own header prints Google's measurement tags by calling `<?= \Cms\Site\Google::head() ?>` in its `<head>` and `<?= \Cms\Site\Google::body() ?>` straight after `<body>`, as a whole-page theme does. Each prints once a page, and nothing while Settings → SEO → Google is empty, so a site whose header already prints its own tags leaves it empty. `head()` takes the page's nonce when the site's Content-Security-Policy asks for one. A thank-you page of the site's own can ask `\Cms\Site\Google::conversion()` for the conversion a form's redirect left, before the page's first byte: it returns the event, the form's ID and the stored submission's ID, once, and null to a reload, another tab or a direct visit.

Announcements, such as a closure, an urgent notice or a sale, are entries of a type with the Announcement archetype, made on Structure → Content types; such a type has no pages. Each says how it shows (a banner across the top, a pop-up over the page, a slide-in at the corner, or in a place the theme has), its tone, a link and its button's words, the pages it shows on, one address a line (`/` the front page, `/about` a page, `/events/*` every page under it; blank, every page), the pages it never shows on, and the publish and unpublish dates every entry has. One shows at a time in each place, the newest first. A visitor who dismisses one is not shown it again until it changes, a pop-up shows once, and a pop-up or a slide-in waits while the consent banner asks. One starting within a day is on the page already and shows at its time by the visitor's clock, so a page kept by a browser or a proxy shows and hides it on time, and a static copy carries every one still to come. A whole-page theme prints them with `<?= \Cms\Site\Announcements::body() ?>` straight after `<body>`, and those for a place of its own with `<?= \Cms\Site\Announcements::slot('sidebar') ?>` there. It restyles them by their classes (`cms-announcement` with `--banner`, `--modal`, `--slidein` or `--slot`, and `--success`, `--warning` or `--alert` for a tone), or draws its own from `\Cms\Site\Announcements::forPath($path)`.

Member accounts are off until Settings → General → Membership ticks "Anyone can make an account"; members can be added in the admin either way, under Members, which that setting links to until the site has its first, and each is emailed a link to choose a password. A member makes an account at `/account/join`, signs in at `/account/sign-in`, asks for a new password at `/account/forgot`, and finds their purchases at `/account/purchases` and their name, address and password at `/account/settings`, where they can delete the account; their orders are kept, without their name, address or telephone. A member is never a user of the admin: their own records, sign-in, session and cookie, so signing out of the admin leaves a member signed in, and the sign-in limits of Security → Login protection are counted apart. An order placed while signed in is the member's, and so is an order placed with their address before they joined, once a link sent to it proves the address is theirs; a past buyer's emailed link to their orders signs them in as the member with that address. A theme draws each page from `account/sign-in.php`, `join.php`, `forgot.php`, `reset.php`, `confirm.php`, `home.php`, `purchases.php` and `settings.php`, found as every body is, or a whole-page theme draws them all from its `account.php`, given `$view` and the same variables (`$member`, `$links`, `$errors`, `$old`, `$csrf`, and `$guard` for the join form). Any template knows who is signed in from `\Cms\Members\Member::current()`, null for a visitor, and every page answered to a signed-in member is sent `no-store, private`.

Courses are entries of a type made on Structure → Content types with the Course archetype, and with Product too when they are sold. The type's Modules and Lessons are made with it, in its group of the column, and neither has pages of its own. A course's own screen holds its curriculum: modules added in place, each with its lessons, both put in order by dragging or by Up one and Down one, and a lesson taken to another module by its Move to. A lesson has its text, its Video (the embed code pasted from Vimeo or YouTube), its Minutes, its Files and a Free preview tick, and a module its title, summary and picture, each on its own screen as well. A lesson's address is its course's followed by its own, unique within the course, so two courses may each have an Introduction. The course's page lists its outline and its Files; a free preview opens to anyone, and every lesson opens to the admin's users and to a member the course is open to, while anyone else who follows a link to one is taken to the course's page and told how to get in. A course By arrangement is shown and never sold. A copy of a course takes its whole curriculum, the copy starting as its type's Copies say (Private unless changed), and a course that has sold, or been opened to anyone, cannot go to the trash: set it to Private to take it off the site. A course not yet on the site asks before it is published with no lessons, no price or no picture, naming what it lacks, and the dashboard lists the courses most recently changed, with their members and lessons, beside the newest members and the latest paid orders. A theme draws a lesson from `lesson.php`, or `lesson-{type}.php` for one type, found as every body is, and a whole-page theme from its own `lesson.php` (or `{type}/lesson.php`), given `$course`, `$module`, `$lesson`, `$outline`, `$previous`, `$next`, `$video`, `$minutes`, `$files`, `$courseUrl`, `$freePreview` and `$staffPreview`. The outline is `partials/course-outline.php`, drawn from `\Cms\Content\Courses::outline($course)`, and a lesson's address is `\Cms\Content\Courses::url($lesson)`. What members read calls a course by its type's Singular label, lower-cased, so a type labelled Online workshop says "Buy the online workshop" (`\Cms\Content\Courses::noun($type)`, with `label()` as written and `aNoun()` to begin a sentence); the outline gives `label` and `noun`, the gate `$courseNoun` and the checkout `$signInNoun`.

Who may open a course is one record for each member and course, saying how it came and when. Bought: a course in an order opens to the order's member once the order is paid, however it is paid, each line of the order opening it once, so the same order paid again opens nothing more. Free: a course whose price is 0, or whose type is not a Product, is taken in one click by a member signed in, and opens on its first lesson; one whose price is left empty is not finished being set up, as any product is, and it can only be given in the admin. Given: a course is given on a member's screen under Members, or to every member ticked on the list at once, each emailed to say so when the email box is ticked. A course is bought signed in, so the checkout asks a visitor with one in the basket to sign in or make an account first, and a basket holds one of each course. An order of courses alone keeps no delivery address and has no Delivery on its page or in its emails (`\Cms\Models\Order::ships($order)`), and bank transfer's and cash on delivery's own words for it speak of no shipping; an owner's own instructions are said as written. A manual order with a course needs the buyer's email, and opens it to the member with that address, or to one made for it and emailed a link to choose a password. A refund leaves a course open: it is revoked on the member's screen and restored there. A course's page offers its first lesson to a member it is open to (`partials/course-door.php`), and the account's front page lists their courses (`$courses` in `account/home.php`); a theme asks the same of `\Cms\Members\Access::has($memberId, $courseId)` and `\Cms\Members\Access::forMember($memberId)`.

A page or an entry can be for members: with its Status set to Members, it is read by the admin's users and by a member signed in, or, with For set to one course's members, only by members that course is open to. Anyone else at its address is told who it is for and how to get in: to sign in or make an account and come back, or to buy the course or start it free. It is never indexed or kept by a cache, and like a password one it is left out of every list, search, feed, the sitemap and a static copy, so link to it from a menu or a page. A type's new entries can start as Members (New entries start as, on Structure → Content types). A library file's Visibility can be Members: it is kept with the private files, never served at its own address, and served by `/files/{id}` to the admin's users and to members signed in; when a course lists it in its Files or a lesson's, only to members that course is open to. A theme draws the gate from `members-gate.php`, or a whole-page theme from its own `members` template, which marks its gate `data-members-gate` as the CMS's does so a static copy leaves the page out; `\Cms\Members\Access::mayRead($row)` says whether this visitor may read a page or an entry.

A member a course is open to marks each lesson done on the lesson's page, where Complete and continue marks it and goes on to the next, and a lesson marked can be marked not done again. The course's page then offers the first lesson not done, in the course's order, with how many are done, and says when every one is; its outline marks the lessons done, and the account's front page lists each course with how far the member is and the lesson to resume at. A reader of a free preview marks nothing, and a user of the admin reading a lesson changes no one's progress; each member's progress shows beside each course on the member's screen under Members. A theme reads the same from `\Cms\Members\Progress::summary($memberId, $course)` (done, total and the next lesson), the outline's `done` on each lesson, and `$canMark` and `$done` in `lesson.php`.

A course credits people with a share of its sales: an administrator names each person and their share on the course's screen, under Credited, as a percentage to two places, and the shares need not add to 100. A Course author, a role below Author, sees and edits only the courses they are credited on, with their modules and lessons, from a list and a dashboard of their own, and is turned away from every other screen. What a course sells for stays an administrator's: a Course author's editor says the price, and has no box for it, its sale or its options. Sales by person, under Shop, gives each credited person's courses for a stretch of days, with their orders, sales, refunds and net as Reports counts them, and their share, rounded down to the cent, with each person's total, and the same rows as a spreadsheet; anyone credited reads their own as Your sales. Soba reports the figures; it never moves money.

A product's page puts it in the basket with a POST to `/cart/add` carrying the page's token (`\Cms\Security\Csrf::field()`), `product_id`, `quantity` and, for a product with options, `variation_id`, the chosen option's id; `post.php` draws the CMS's own form. The same POST also takes several lines, `items[n][product_id]`, `items[n][quantity]` and `items[n][variation_id]`, beside those fields or instead of them, so a product's own form can offer its extras as tick boxes and one button adds the product with the extras chosen. A line with no product or a quantity of 0 is skipped, and a line with no quantity is one of it, so a tick box sending an extra's id is the whole of the extra. Each line is checked as one on its own is, and one notice says what went in and names any line that could not go in, and why. One POST adds at most 50 lines. Here the extras are products 31 and 32, and 32 has options 7 and 8:

```php
<form method="post" action="<?= htmlspecialchars(\Cms\Helpers\Url::page('cart/add')) ?>">
    <?= \Cms\Security\Csrf::field() ?>
    <input type="hidden" name="product_id" value="<?= (int) $product['id'] ?>">
    <input type="number" name="quantity" value="1" min="1">
    <label><input type="checkbox" name="items[0][product_id]" value="31"> Carry case</label>
    <label><input type="checkbox" name="items[1][product_id]" value="32"> Spare strap</label>
    <select name="items[1][variation_id]">
        <option value="">Choose a length…</option>
        <option value="7">Short</option>
        <option value="8">Long</option>
    </select>
    <button type="submit">Add to basket</button>
</form>
```

A shop takes cards on Stripe's own page once config.php names its keys (`stripe`: the mode, test or live, and each mode's secret key and webhook signing secret) and Settings → Shop ticks Card. The customer places the order and pays on Stripe's hosted page; no script of Stripe's runs on the site and no card number reaches it. The order is marked paid when Stripe says so, never by an address: by Stripe's webhook, at `/webhooks/stripe`, which Stripe's dashboard sends checkout.session.completed, checkout.session.async_payment_succeeded and charge.refunded, signed with the endpoint's secret; or, as the customer comes back from Stripe's page, by the session they paid in, asked of Stripe with the key. Whichever comes first marks it paid, and the other, or an event sent twice, changes nothing more; while Stripe is still confirming a payment, the order's page offers no second one. Paid, the order keeps Stripe's payment reference, which opens the payment in Stripe's dashboard, and the paid email, `order.paid` and a course's access follow as for any paid order. Coming back without paying, the order's page offers Pay by card again. A refund recorded on the order is made at Stripe, and one made in Stripe's dashboard is recorded on the order. A manual order offers no card. A basket with nothing to deliver, such as courses or memberships, is asked no street address at the checkout; its country and province are still asked, since they decide the tax.

Bookings are entries of a type made with the Bookable archetype, which is a product too: each offering has its minutes, the most people in a group and its price for each person. Bookings → Schedule says when they run: seasons, each with its days, its weekdays and the times something starts, with how many groups can start at each; changes over a span of days (closed, other times, fewer people out at once, smaller groups); and one-off times. The times are kept in step as the schedule changes, and a time anyone has booked is never moved or deleted, only closed and said so. Settings → Bookings decides how groups fill a time (each booking its own group, everyone at a time one group, or one booking for each offering at a time), the gap after a group, the most people out at once, when booking online closes, how long a place is held while it is paid for by card, the cancellation terms and a waiver (each booking keeps the version it agreed to), where requests go, the reminder before a booking and the thank-you after it. An offering's page draws the Book form: its days and times with the places left, the party, the questions of a field group placed on its type's bookings, a question with a rule shown only for the answer it names, and the terms. A booking goes through the basket and the checkout, its place held under a lock on its day so two people cannot take the last one: paid by card, it holds its place while it is paid for and is confirmed when it is; taken without paying online, it is requested, and an email to where requests go has links that confirm or decline it after asking. Each booking has its own page, found by its token, with Add to calendar once it is confirmed. The bookings are run from Bookings → Calendar (a day's times, a week, the day sheet on screen and on paper, Email everyone booked, a day or a time closed) and Bookings → Bookings (every booking, and each one's screen with its history and notes, to confirm, decline, cancel, restore, move, change the party, and mark who arrived or did not), and a time is booked from the admin under the same rules, each rule a booking breaks named and Book anyway past it. A theme draws a booking's page from `booking.php` and the form from `partials/book-form.php`.

Rentals are entries of a type made with the Rentable archetype, a product too: each item has its day, week and month rates, its deposit, the hours a day includes on its meter, its extra-hour rate and its late rate, whether it has an hour meter or takes fuel, whether it is booked and paid online or reserved and paid in person, and its units, each numbered, with a serial number only the admin shows. A rental is charged for every day from its pickup day through its return day, both counted, so back the same day is one day and Monday to Sunday a week. Settings → Rentals decides how a span is priced from the three rates, the fees on a rental, each its own line of the order, taxed or not, and what may be charged at return, such as cleaning, whether closed days are charged, the turnaround after a return, how long units are held while a basket is paid for, when a deposit is held on the card and when it is charged instead, delivery, what a Shop manager may do at the counter, where requests go and the cancellation terms. It also decides whether the checkout asks the renter's street address, the time they pick up, within the day's hours in Business details, and where a pickup will be used. A field group placed on the Rentals of a type asks its questions at the checkout and when a rental is added in the admin, such as an emergency contact, and what the renter answers shows on the rental's screen, the day sheet, the emails and the rental's own page, and heads every signed copy below the site's own details. A basket of items paid online is paid by card on Stripe's page, which keeps the card; a basket with a reserved item, or on a site that takes no cards, is a reservation request confirmed or declined from its email or Rentals → Rentals. Documents to sign (Rentals → Documents) are read and signed in the checkout, each kept as a PDF with the rental and emailed to the renter, and one still unsigned is signed at the counter. A rental's Check out card lists what is still to do before check-out, each where it is done: a document still to sign, and a deposit taken in person still to record, with its amount and the form for it. On a phone the screen follows the counter's work, with the history last. A line of its own in a document's wording, `[initials: what they initial]`, asks the signer's initials there, at the checkout and the counter, and the signed copy prints them beside that clause. The rental agreement is written as a PDF at check-out and again when everything is back, emailed to the renter and listed with the signed copies; the site's own copy names each unit's serial number. Each rental is checked out and in from its screen on a phone, with photo ID examined, condition photos, each unit's condition in words and its hours and fuel where its item reads them, out and back, the person at the counter signing for the site, and the deposit approved from a code the renter scans; at check-in the hours over, the days late, fuel and the charges at return are offered to charge or waive, kept from the deposit as far as it goes, the rest owed and taken in person or from the card kept, and the renter is emailed the itemized statement; the days are planned on Rentals → Calendar, and the day's pickups and returns are on the day sheet. The calendar draws each item over its units with how many are free each day, each rental as one bar across its days, drawn by its state as asked for, booked, out, due back or overdue, and each span out of service as a bar with its reason; it lists overdue rentals above, with their telephones, a bar opens the rental's facts, a plus on an empty day starts a rental of that item from that day, and its days, item and search are part of its address. A unit in the shop for a repair is put out of service for those days, from its item's Units card or its name on the calendar, and is offered to nobody on them. Stripe's webhook needs payment_intent.amount_capturable_updated, payment_intent.succeeded, payment_intent.canceled and charge.refunded beside the events an order uses.

A theme draws an item's rates and form from `partials/rent-form.php`, and every renter's screen from these:

- `POST /cart/rent`, with the page's token, `item_id`, `pickup` and `return` (days as 2026-12-06) and `quantity`, puts an item in the basket for those days; with no days it takes the basket's own, so an attachment goes in beside its machine in one tap. `POST /cart/rent/dates` with `pickup` and `return` moves every line to new days. A line is removed or changed as any is, by its key on the basket's form.
- `GET /cart/rent/quote?item=&pickup=&return=&quantity=` answers JSON by the rule the basket uses: `ok`, `error`, `days`, `fee` and `fee_text`, `unit_fee`, `made`, `parts` (each `unit`, `count`, `rate`, `amount`, `rate_text`, `amount_text`), `deposit` and `deposit_text`, `fees` (the site's fees on it, each `name`, `amount` and `amount_text`), `free` (units free for those days), `units` (how many the item has, never which), `booking` and `text`, the quote in a sentence.
- Each basket line of `Cart::items()` that is a rental has `rental`: `pickup`, `return`, `words` (the days in words), `days`, `parts`, `made_words`, `unit_fee`, `deposit`, `booking` and `free`. `Cart::count()` counts its units.
- `shop/cart.php` and `shop/checkout.php` are handed `$rentals` (`\Cms\Rentals\Basket::summary()`), null without rentals: `request`, `span` (the days every line shares, or null), `deposits` and `deposits_text`, `deposit_how` (in_person, hold or charge) and `deposit_words`, `held_minutes`, `delivery` and `delivery_terms`, `terms`, and `documents`, each with `id`, `title`, `version`, `wording`, `parts` (the wording in order, each a `text` or a mark for initials, with its `mark` number and `label`) and `covers`.
- `shop/checkout.php`'s `$rentals` also has `asks` (`street`, `time`, `jobsite`, each true or false), `pickup` (the earliest pickup day), `hours` (`opens` and `closes` that day, or null) and `hours_words`, and `questions`, the fields asked, each drawn with `\Cms\Bookings\BookForm::question()`.
- The checkout posts `rental_delivery` (1 for delivery), `rental_delivery_address`, `rental_delivery_notes`, `rental_terms`, and for each document `doc[id][name]`, `doc[id][signature]`, `doc[id][agree]`, `doc[id][version]` and, for each mark, `doc[id][initials][n]`. The signature is drawn by `assets/js/signature.js` on a `canvas[data-signature-pad]` inside `[data-signature]`, which writes it into the `[data-signature-value]` input beside it.
- The checkout also posts `rental_pickup_time` (as 09:30), `rental_jobsite`, and `answers[key]` for each question; with the street asked, the billing fields `billing_line1`, `billing_line2`, `billing_city` and `billing_post`. A form with `data-logic-prefix="answers["` that links `assets/js/logic.js` shows each question only for the answer its rule names.
- `shop/order-received.php` is handed `$rentals` (`\Cms\Rentals\Checkout::confirmation()`), each with `id`, `status` and `status_words`, `request`, `pickup_words`, `return_words`, `delivery`, `next` (what happens next, a sentence each), `documents` (each signed copy's `title` and `url`, its PDF), `details` (what the renter told us, each with `key`, `label` and `value`) and `url`, the rental's own page, drawn from `rental.php`.
- `rental.php`, the renter's own page, is handed `$agreements` (`\Cms\Rentals\Agreement::forRental()`), each with `id`, `stage` (out or back) and `made_at`; `\Cms\Rentals\Agreement::title($a)` names one, and `/rental/{token}/agreements/{id}` opens its PDF.
- An archive or category page reached with `?pickup=&return=` is handed `$rentalSpan`: `pickup`, `return`, `words` and `free`, how many units of each item it lists are free then, by the item's id.

A site that prints its own tags and sends its own conversions sets `'site_sends_conversions' => true` in `config.php` and leaves Settings → SEO → Google empty. The CMS then prints nothing of Google's, and a real submission's conversion is still carried to the form's after-sending page ("After sending without JavaScript, go to", with "Go there after a send by script too" ticked for a form sent by script). A site's own form prints the form's hidden fields with `\Cms\Forms\Guard::fields()`, posts to `/forms/{id}/submit` with `Accept: application/json`, and reads `{success, message}`, plus `redirect`, the after-sending page as a path, to go to when there is one. A refusal adds `errors`, each field's message by its name, and `code`, the rule a post the guard turned away broke (`expired`, `too_fast` …).

Or the CMS draws and runs the form itself: a site's page prints the form placed at one of its places (`\Cms\Models\Form::byPlace('contact')`, drawn with `\Cms\Helpers\Shortcode::process('[form id="N"]')`) in the site's own markup, set on the form's Settings → On the page: the form's id and classes, its button's classes, each field's name as its id, its messages above or below it in a region that speaks, and each answer checked on the page in its field's own words (its autofill word, lines, empty choice and messages are the field's). A refusal without JavaScript comes back to that page with everything typed and each message under its field, and a page left open renews its token, so nothing typed is lost.

A whole-page theme that prints the site's title, tagline or footer text itself gets each in the language of the page it is drawing from `\Cms\Site\Language::option('site_footer_text')` (or `'site_name'`, `'site_tagline'`), and the page's language tag from `\Cms\Site\Language::current()`. Its link to the page in the other language is `\Cms\Site\Language::other()`: that language's tag, its name in itself, and the address, null on a site with one language.

A page given a Parent on its editor is at its parent's address and then its own, `/about/history`, however deep, and its breadcrumb names each page above it. Asked for at another address that ends in its own part, the one it had before it was put under a page or under a page it has left, it answers with a redirect to where it is, and a page that is moved or renamed leaves a redirect from each address it and the pages under it had. A rule under Tools → Redirects from a page's address to that page's own part alone, `/about/history` to `/history`, is not followed, since the page is there. Two pages in one language cannot end in the same part, whatever they are under. A site's own code asks `\Cms\Helpers\Url::pageOf($page)` for a page's address and `\Cms\Models\Page::pathOf($page)` for its path.

A page has a summary, as an entry has an excerpt: plain text, on its editor under its text, for a theme to print with the page's title (`$page['excerpt']`), and the page's search description when its own is blank. Search looks in it and shows it, and the page's history and copies keep it.

A theme that prints a type's entries on a page, a contacts type on a Contacts page say, names it in its theme.json by the page's address: `"page_lists": {"contact": ["people"], "visit": ["terms:location"]}`, a type by its key and a taxonomy's terms as `terms:{key}`, and a page under another by its whole address (`about/history`). That page's editor then says, above its text, where the list comes from, with Open and Add for each, and calls its text the page's introduction, so its entries are one click away. A name that is not a type or a taxonomy is said in the log and left out. A site's own code asks `\Cms\Site\PageLists::forPage($page)` for what a page lists.

A site that draws its own head around an entry it reads through the models gets what the entry's own page prints from `\Cms\SEO\Head::forEntry($post)`: its title, description, robots, social image and canonical address, every variable resolved. Its text, shortcodes run, is `\Cms\Models\Post::renderedContent($post)`. A whole-page theme draws a password-protected entry's gate with a `password` template of its own, handed the entry, the field to post (`$passwordField`) and whether the password given was wrong (`$passwordError`); without one the gate is the CMS's own.

A site whose own pages number their lists another way, `?p=2` say, names that in `config.php` (`'paging_parameter' => 'p'`), and the CMS's archives, term pages and front page number theirs the same way; a static copy follows it.

A site moving its form here from one that numbered its own leads keeps the numbers going: its history is imported with its own numbers, and `php admin/bin/form-numbers.php next 1001` makes the next new submission #1001, refused at or below the highest number used. History imported later below it keeps its own.

A site whose theme loads an icon font keeps the icons written into an entry's text, `<i class="fa-solid fa-phone" aria-hidden="true"></i>`, by naming the font's classes in `config.php` (`'icon_classes' => ['fa-solid', 'fa-regular', 'fa-brands', 'fa-*']`, a `*` standing for the rest of a name). Those classes and `aria-hidden="true"` are kept on `<i>` and `<span>`, empty as an icon is, and every other class, style and attribute still goes.

A theme whose stylesheet gives content classes of its own, a logo picture or a row of pictures, names them in its theme.json by tag, each a list of classes or a class and its name: `"content_classes": {"img": ["logo"], "p": {"gallery-row": "Row of pictures"}}`. Content keeps each on its own tag only, beside its alignment, and the editor offers them in its Style menu. A tag whose classes content may not keep (`i` and `span` are `icon_classes`'s) and a name that is not a class are said in the log and left out.

A template that draws its own `<img>` gets any picture's address, size and alternative text, and the address of each narrower width, from `\Cms\Models\Media::image($id)`, all as paths from the site's root, so a site that answers on more than one host name loads them from itself. An entry's featured image is `Media::image($post['featured_image_id'])`.

A picture has a focal point: the part of it that stays in view where a frame cuts the picture to its own shape. It is set in the media library, in a picture's details, by clicking the picture or dragging its dot, and Back to centre takes it away again. `Media::image()` gives it as `focus`, two whole numbers from 0 to 100, how far across the picture and how far down (`['x' => 50, 'y' => 20]`), and as `position`, the same written for CSS (`50% 20%`); a picture with none set has the centre in both. A template that cuts a picture to a frame prints it on its `<img>`, `style="object-position: <?= $image['position'] ?>"`, as Soba's own templates do for a gallery's grid tiles and a product's thumbnails, and only for a picture that has one set. `Media::gallery()`, a picture place and a settings page's picture give `focus` and `position` as `Media::image()` does. The point stays with the picture when its file is renamed or replaced. An export of entries carries the point of each entry's featured image, and an import gives it to the picture it finds for that image when the picture has none.

A field written in code, in a content type's, a taxonomy's or a settings page's `'fields'`, takes the options [docs/fields.md](docs/fields.md) lists, each with an example: when it shows (`logic`), its help text (`instructions`), its width, a number's limits, a select's choices and the rest. An option the CMS does not know, a type it does not know or a logic rule it cannot read, such as a misspelt one, is said in the PHP error log, once and then again an hour later while it is still there, so a typo never fails silently.

A field can be shown only for one of an entry's terms, named by its slug: its logic rule names the taxonomy as `tax:location` and the term by its slug, `['field' => 'tax:location', 'op' => 'is', 'value' => 'harbour']`. It appears as the term is ticked, and a required one is refused on save when it is shown and empty, since the save asks the rule of the entry's terms as the editor does. A rule naming `taxonomy_location` with a term's id keeps working, on save now too.

A Phone field (Field groups → Phone, or `'type' => 'phone'`) keeps a number as typed and refuses one that cannot be dialled as written, by the rule Business details use: ten digits in Canada and the rest of +1, else a + and the country's code. An entry's page prints it as a link to call it, and a template that draws its own gets the number to dial from `\Cms\ContentType\FieldDisplay::dialable($value)`. An Email field refuses an address that is not one and is printed as a link to write to. In a repeater, a column ticked Required must be filled in every row, and a phone, email or number column is checked as its own field is, each refusal naming the row and the column.

A File field (Field groups → File) keeps a library file by its id: a user picks one in its picker, which lists only the kinds its File types box names (`pdf, docx`), or every kind when it names none, or upload one there. An entry's page prints it as a link with its name and size. A template that draws its own link gets the file's address, title, size in bytes and in words, type and extension from `\Cms\Models\Media::file($id)`, null for none. Since the field keeps the id, a file renamed in the library is followed.

A taxonomy's terms can have fields of their own, such as a location's address, phone, map link and photo: registered with the taxonomy in code (`'fields' => [...]` in `TaxonomyRegistry::register()`, the same shape as a content type's), or a field group placed on the taxonomy in Structure → Field groups. An editor fills them in on each term's screen, where they are checked as an entry's are, and the term's page prints them as an entry's fields are printed. A template reads them with `\Cms\Models\Term::meta($termId)`, each value as the field keeps it on an entry, and prints one with `\Cms\ContentType\FieldDisplay::html($field, $value)`.

A Gallery field (Field groups → Gallery) keeps pictures in order, each with a caption of its own. Many photos can be dropped on it at once, each shown as it uploads, or several added from the library at once, dragged into order by their grips, and each given a caption with its pen. An entry's page draws it as a gallery is, in the field's layout and columns, its pictures opening full size when the field says so. A template that draws its own gets its pictures from `\Cms\Models\Media::gallery($value)`: each what `Media::image()` gives, with its `id` and `caption`, in order; on a settings page, `\Cms\Site\Settings::gallery('page', 'key')`.

The library takes files up to 10 MB unless `config.php` names the site's own limit in megabytes (`'upload_max_mb' => 50`, 2048 at most). A file larger than PHP takes in one request is sent in pieces, each a request of its own, so the limit is the site's, not PHP's upload limit. A HEIC photo, a phone's own format, which PHP on most hosts cannot read, is drawn and sent as a JPEG by a browser that can draw one, as Safari can; another says so and sends nothing.

A spot on the site's own pages that shows one picture an administrator picks, such as the picture at the head of a service's page, is a picture place. The site lists it in its `places.php` with `'kind' => 'picture'`, and Files and media → Picture places shows each one with the media picker to choose, change or remove its picture. The template asks `\Cms\Helpers\Places::picture('its-key')`, which gives what `Media::image()` gives, or null where no picture is picked or the picture has left the library, and then draws its own file. A spot that a gallery of one picture showed, as a gallery place, keeps its picture: the first time it is read as a picture place, the gallery's first picture becomes the spot's and the gallery leaves the place.

The words, pictures and addresses a site's own templates print, such as a motto, a button's label or an outside address, can be changed in the admin, on settings pages of the site's own. The site declares each in `admin/config/settings-pages.php`, which updates never touch:

```php
\Cms\Site\SettingsPages::register('site-text', [
    'label'    => 'Site text',
    'role'     => 'editor',
    'sections' => [
        ['label' => 'Home', 'fields' => [
            ['key' => 'motto', 'label' => 'Motto', 'type' => 'text', 'required' => true],
            ['key' => 'banner', 'label' => 'Banner', 'type' => 'image'],
        ]],
    ],
]);
```

Its fields are written as a content type's are, with every field type, and a page of one section may give `'fields'` alone. `role` is the least role that may open the page, administrators unless it is named; its row is in Settings, or under Dashboard with `'place' => 'top'`, and `'icon'` names the row's mark. A field group can be placed on a page as well, from Structure → Field groups, and its fields follow the page's own. A template reads each value in the language its page is drawn in: `\Cms\Site\Settings::text('site-text', 'motto', 'Its default')` gives the words as typed, to escape where they are printed, `::image('site-text', 'banner')` what `Media::image()` gives or null, `::rows()` a repeater's rows, and `::get()` the value as kept, rich text as clean HTML. With a second language, each page has a tab for it, where a field left empty shows the site's own and a tick box is the same in both. Each save is a line in Security → Activity log → Changes.

Business details, Settings → Words, Appearance → Menus, Appearance → Admin menu and Tools → Redirects are administrators' unless `config.php` grants them to a role below: `'grants' => ['editor' => ['business', 'words', 'menus', 'admin_menu', 'redirects']]`. A grant reaches its role and every role above it, so editors' screens are shop managers' too. The screen's door, its API and the sidebar each ask `\Cms\Auth\Auth::can('business')` and the like, so an editor so granted sees and opens those screens and still not Settings, Security or Users. A role or a screen named there that is not one is said in the log and left out.

The dashboard can open on a site's own panels, such as this week's events or a table to fill in, declared in `admin/config/dashboard.php`, which updates never touch:

```php
\Cms\Site\DashboardPanels::register('this-week', [
    'title'  => 'This week',
    'role'   => 'editor',
    'width'  => 'half',
    'render' => static fn (array $user): string => '<p>…</p>',
]);
```

A panel's body is what its `render` returns, or what a template prints, `'template' => 'dashboard/this-week.php'` in `admin/site/`, given `$user`. It is printed as the site's code gives it, so the panel escapes what it prints from the database. `role` is the least role that sees it, everyone unless it is named, and `width` is `full` (the default), `half` or `third` of the row. The panels come first, above the dashboard's own, in the order declared; `\Cms\Site\DashboardPanels::instead();` puts them in place of the dashboard's own for anyone who sees one. A panel that fails says so in a sentence and in the error log, and a row that is not one is left out and said in the log.

The dashboard's own panels can each be kept to the roles a site names, in the same file: `\Cms\Site\DashboardPanels::own(['counts' => 'admin', 'recent-sales' => 'admin', 'recently-edited' => 'admin']);` names the least role that sees each, or `false` for no one. The keys are `next-steps`, `form-entries` (the unread entries' notice), `sales-this-month`, `counts` (each type's count and the pages'), `rentals-today`, `courses`, `newest-members`, `recent-sales` and `recently-edited`. A name only narrows: a panel stays with whoever it was drawn for before, so `'recent-sales' => 'author'` shows authors nothing, and a panel the site does not name is drawn as it always was. What a role does not see is not read from the database for it. A key or a role that is not one is said in the log and the panel left as it is.

A site's own scheduled tasks, such as switching a live stream off at the end of an event day, are declared in `admin/config/tasks.php`, which updates never touch:

```php
\Cms\Site\Tasks::register('stream-off', [
    'every'   => 'day 23:00',
    'run'     => 'tasks/stream-off.php',
    'timeout' => 60,
]);
```

`every` is `N minutes` or `N hours` from the last run, or a time of day in the site's time zone: `day 23:00` every day, `monday 06:00` every Monday. `run` is a file in `admin/site/` or a callable, and `timeout` the seconds it may take, 60 unless named and 600 at most. Tasks run as the CMS's own due work does: by `php admin/bin/run-due.php` from a cron where the host has one, and otherwise by visits, which look at most every ten minutes and run what is due after the page is sent, one task at a time under a lock. A task first seen waits for its first time, and a time that passed with no visit runs at the next one. Each run is kept with how it ended and what it printed: Tools → System health lists each task with its next run and a line for each run, and a failed run, or one past its timeout, needs attention there and in `php admin/bin/health.php`. `php admin/bin/run-due.php --task=stream-off` runs one now, whatever its time.

A site's own tool, a screen of its own behind the admin's sign-in such as a report or a studio, is a row in `admin/config/admin-tools.php` and a file, `admin/site/tools/<path>.php`. Updates touch neither:

```php
return [
    ['label' => 'Reports', 'path' => 'reports', 'icon' => 'reports', 'role' => 'editor', 'frame' => true],
];
```

It answers at `/admin/tools/<path>` and every address under it, for the role its row names, administrators unless it names one. Its row is in the sidebar's Tools, or under Dashboard with `'place' => 'top'`. With `'frame' => true`, the tool is drawn inside the admin's frame: its file runs once the admin has loaded, with the admin's template functions (`h()`, `icon()`, `partial()`), so it defines none of its own, and it returns its page, `return \Cms\Site\Tools::page('Reports', $html, ['back' => ['Tools', $toolsUrl], 'subtitle' => '…']);`, which the admin draws with its top bar and sidebar, the tool's row lit. Its forms carry `Tools::csrfField()`, and a POST without it is refused before the tool runs, as on every admin screen, and a POST that changes something is a line in Security → Activity log → Changes. `Tools::flash('Saved.')` leaves a line for its next page, `Tools::mediaPicker('picture', $id, ['label' => 'Picture'])` is the picture field an entry has, posting the picture's id, and `Tools::url('rows/4')` is an address in the tool. Its own actions (`?do=…`) and files under `/assets/` answer for themselves: whatever its file prints, when it returns no page, is sent as it is. Without `'frame'`, its file runs before the admin's template functions exist and prints its whole page, as tools always have, and takes its lines with `Tools::takeFlashes()`. A POST to any tool carries the form token, the hidden field `Tools::csrfField()` prints or, from a script, the `X-CSRF-Token` header: one without it is refused before the tool runs, an action's (`?do=…`) with a JSON 403, `{"ok":false,"error":"csrf"}`. A row with `'csrf' => false`, for an address another service posts to such as a webhook, takes a POST without it, and the tool checks its sender itself.

The admin's column can follow a site's users and what each of them does rather than its content types. `admin/config/admin-menu.php`, which updates never touch, returns the column as rows under the site's own headings:

```php
return [
    ['type' => 'event', 'label' => 'Events'],
    ['heading' => 'People', 'rows' => [
        ['type' => 'people'],
        ['terms' => 'group', 'label' => 'Groups'],
    ]],
    ['heading' => 'Website', 'rows' => [
        ['page' => 'about', 'label' => 'About'],
        ['screen' => 'media', 'label' => 'Photos', 'icon' => 'image'],
        ['settings' => 'site-text'],
        ['tool' => 'reports'],
        ['url' => '/admin/forms/3/submissions', 'label' => 'Applications', 'icon' => 'envelope'],
    ]],
    ['cms' => 'Running the site'],
];
```

A row is a type's list, by its key; a taxonomy's terms; a page's editor, by its address; a site tool, by its path; a settings page the site declares; one of the CMS's own screens, by its address under the admin's (`'media'`, `'forms/submissions'`, `'settings/business'`); or an address, which names its `label`. Each may give its own `label` and `icon`, and a `role`, the least role that sees it. A row is shown only to an account its screen lets in, a grant included, so nobody meets a row that turns them away, and it lights on its own screens: a type's on its list, its entries, Add new and its trash. A row under no heading sits under Dashboard. Whatever the file leaves out has no row, still opens by its address, and a type is still offered by + New. An administrator sees the same rows, then the CMS's own groups, Files and media to Security, under one heading, Administration unless `'cms'` names it, less the screens the file has placed. A row that is not one is said in the log and left out.

Appearance → Admin menu arranges the same column on a screen, kept in the database as the `admin_menu` setting, so a backup and Import and export carry it and an update never touches it. It lists every row the column has, where it sits now: Dashboard and the rows beside it, each type's list, Add new and taxonomies, and the CMS's screens under their headings, a site's own settings pages and tools among them. A row can be hidden, renamed and moved, to the top level or under a heading, by dragging it as a menu's items are dragged or with its Move links, and headings can be added, renamed, moved and removed. Hiding a row hides only the row: its screen opens as before, Find still finds it, and each role still sees only the rows it may open. The column is arranged for everyone, or for one role with an arrangement of its own, and a preview beside the list draws it as each role sees it before it is saved. The same screen sets which types + New offers and which the dashboard counts. Put back the CMS's column puts the whole column back, and a heading's Put back as the CMS draws it puts back that heading. A screen or type that comes after the saving is in the column where Soba puts it, marked new on the screen until it is saved again. With nothing saved the column is Soba's, and while `admin/config/admin-menu.php` is there the file arranges the column and the screen says so.

A type registered in code can add rows of its own to its group in the column: `'nav_items' => [['label' => 'Reports', 'url' => '/admin/tools/reports', 'icon' => 'reports', 'role' => 'admin']]`, each an address (`'url'`) or one under the admin's (`'slug'`). `'role'` is the least role that sees the row, every role's when it names none; a role there is none of is said in the log and the row left out. A taxonomy on a type and its child types is listed once in their group, with the type, and one on a single child type with that child.

A type registered in code has its archetypes' fields on its editor, each archetype's in a card of its own, and leaves out the ones it has no use for by naming them: `'without' => ['product_sku', 'product_needs_delivery', 'product_manage_stock', 'product_stock_qty', 'product_stock_status']` on a course taken online, registered with `'archetypes' => ['course', 'product']`, leaves its editor the price and the sale. A field left out is not drawn and never saved, and an entry's page, its card and the shop read it as never set, whatever an entry kept from before: such a course is never posted, counted or sold out. A type sold as one thing leaves out its Options card by naming `'options'` among them, and a course has none: an entry that has options already keeps the card, so they can be taken off. A field the type declares itself under the same key stays, and so does one that a field group of the site's holds. A type made on Structure → Content types leaves an archetype's fields out with the boxes under the archetype, when it is made and afterwards: unticked and saved, a field leaves the archetype's field group and is read as never set, and ticked again it comes back. A type made a Course and a Product starts with the product's delivery and stock unticked.

A site's code can change one menu item without writing the menu whole, such as a live stream's address kept on a settings page that a menu item points at too: `\Cms\Models\MenuItem::findByUrl($old)` gives every item pointing at an address, linked or following a page, an entry or a term at it, and `MenuItem::update($id, ['url' => $new, 'label' => 'Watch live', 'target_blank' => true])` changes that item's label, address and new tab and nothing else, an address making it a link to that address. An address is a path on the site, `#` or `?`, or an `http`, `https`, `mailto` or `tel` address; anything else, an empty label or a key it does not take is refused with an `InvalidArgumentException`, and nothing is written.

What users see on a type's screens can follow their roles, on its Content Types screen or in code: `'panels' => ['author' => 'admin', 'seo' => 'admin']` shows an entry's Author and Search engines panels to that role and those above it, and `'list' => ['address' => 'admin', 'author_filter' => 'admin', 'bulk' => 'admin', 'meta' => 'admin', 'group_by' => 'section']` does the same for its list's addresses, Author filter, bulk actions and each row's author and date, `false` showing one to no one. A panel not shown leaves what an entry holds as it is when the entry is saved, and a bulk action not offered is refused. `group_by`, a Choice field's key or a taxonomy's as `tax:location`, lists the entries under a heading for each of its values, in their order, those with none last; grouped by a taxonomy, a row leaves off the term its heading names. A taxonomy's `'add_terms' => 'admin'`, or Who may add a term on its screen in Structure → Taxonomies, says who may add a term, asked alike by an entry's screen, the API and the terms screen; editing the terms there are stays an editor's. Whatever a type or a taxonomy does not name stays as it was.

The top bar's Find box finds anything by its name as one types: the admin's own screens as the person's column names them, entries of every type, pages and terms, each with its kind, an entry's its type's name, best first. Choosing one opens it, and Enter opens the one chosen or the first. It offers only what the person may open: an author their own entries, pages and terms whoever edits them, and no screen whose door would turn them away. `GET /api/v1/find?q=…` gives the same list as JSON, `{"results": [{"name", "kind", "href"}]}`, to a signed-in account.

A repeater of short values, such as prices by weight, can be drawn as a table, its columns side by side and each row on one line: `'layout' => 'table'` in code, or Layout → Table in Structure → Field groups. With `'preset_rows' => ['field' => 'weight']`, or "Its choices are the rows" ticked on a Choice column, that column's choices are the rows, each named by its choice, with no Add row or Remove. In a table, Enter moves down a column, and a block pasted from a spreadsheet fills the cells from the one it lands in, each checked as a typed value is; what had no row or no column to go in is said, by how many lines and cells. A number column takes `'decimals' => 2`, `'prefix' => '$'` and `'suffix' => 'kg'`, as a number field does (Decimal places, Shown before it and Shown after it in Structure → Field groups), and a number prints with them wherever it is shown, a list's column and a page alike: 1250 with two places and a $ before it is $1,250.00, and a price the shop reads with none of its own is money, as the shop prints it. What is kept is the same JSON in either layout, so templates read it as before.

A type's entry list can show more beside each title: a field, a taxonomy's terms or how many entries of a child type each has, set on the Content Types screen under Its list, or in code with `'list_columns' => ['event_start_date' => 'Starts', 'tax:venue' => 'Venue', 'children:session' => 'Sessions']`. A field's column prints as the field does, a number with its prefix, suffix and decimal places, and sorts the list when its heading is pressed, and `'default_sort' => ['field' => 'event_start_date', 'order' => 'asc']` orders it until then. An event type's list opens on Upcoming, soonest first, beside Past, newest first, as its public list is ordered. A type for sale offers a Stock filter only when it keeps stock, and its bulk edit changes a price, a sale price or a count only where the type has that field: an item rented by the day is offered none of them.

A hand-ordered type's list, such as a list of people or of products, is arranged by dragging. Shown in its own order, with no search, filter or sort and every entry on one page (a longer list says how to show them all on one), each row has a grip, and Up one and Down one among its actions for a keyboard; the new order is kept as each row is dropped, and the public page that lists them follows it. A list grouped by a Choice field or a taxonomy is arranged within its groups. A child type's list has a filter by its parent, and filtered to one, its entries are arranged within it, in the order `\Cms\Models\Post::childrenOf()` gives a template.

A parent's children can be added, arranged and filled in on the parent's own screen, such as an event's sessions with their photos. On the Content Types screen, a type's Its children ticks the columns each row of a type that belongs to it shows; in code, `'children' => ['session' => ['columns' => ['title', 'speaker', 'photos']]]`, each the child's title or one of its fields that is text, a number, a date, a choice, a tick box, a picture, a file or a gallery. The parent's editor then has a panel of them in their order: a row is added in place and saved as it is added or changed, through the child's own checks, a refusal said in its row; a gallery takes many photos dropped at once and a caption on each; rows move by their grips or by Up one and Down one; and each has Edit, for its own screen, and Trash. The order is kept within the parent, and a template gets the children in it from `\Cms\Models\Post::childrenOf($parentId)`.

A type whose entries are always titled the same way, such as a weekly report named for its place and its date, makes their titles and addresses from their fields: on the Content Types screen under Titles and addresses, or in code with `'title_pattern' => '{tax:location} report, {report_date:F j, Y}'` and `'slug_pattern' => '{id}-{tax:location}-report-{report_date}'`. These are the tokens search titles use, and more: `{report_date}` is a field's value (a choice's label, a date as kept), `{report_date:F j, Y}` a date in PHP's date letters, `{tax:location}` the entry's terms in a taxonomy, `{id}` its number, and the site's own, such as `{sep}`, as in a search title. An entry saved with its title left blank is titled by the pattern, and its title box shows what the pattern makes, so the title follows its fields until someone types one of their own; an entry whose address is not typed is addressed by its pattern, an `{id}` filled in once it is first saved. A token that names nothing the type has is refused on the screen and said in the log from code.

Copy, on a type's list, starts the next entry from one already there. A type says what a copy is: on the Content Types screen under Copies, or in code with `'copy' => ['suffix' => '', 'status' => 'same', 'skip' => ['legacy_id', 'legacy_*']]`: the words after a copy's title, "(copy)" unless the type says otherwise and none allowed; whether a copy keeps its original's status, Private unless the type says so, since a published copy is on the site at once; and the fields a copy never takes, such as an import's id for the original, by key, a `*` standing for any ending. A copy's address is made from its title as a new entry's is, so one that keeps its title is at its original's address and `-2`.

A child type's editor names each entry it may belong to by more than its title when the type says how, in the same tokens, over the parent's own fields: on the Content Types screen under Belongs to (Each named as), or in code with `'parent_label' => '{event_start_date:D, M j} · {event_location} · {title}'`, so a weekly event reads as its date, its place and its title rather than one title many times over. An event type's are listed those to come first, soonest first, then those over, newest first, as its public list orders them, and a long list has a box above it that narrows it as one types, the first match chosen.

A type whose entries are made to be seen at once, such as a weekly event, can start each new entry Published rather than Private: "New entries start as" on the Content Types screen, or `'default_status' => 'published'` in code. Copies and translations keep their own rules.

A type can call its entries' title something of its own, such as Name or Venue: Title label on the Content Types screen, or `'title_label' => 'Name'` in code. It labels the title box on each entry's editor and heads the type's list and its trash, and an entry saved without one is refused in those words. Left blank, the box says "{Singular} title" and the list "Title", as before.

A type's archive, the list of its entries at its own address, can have its own title, description and sharing image in search results and when it is shared, on its first page: Settings → SEO → Archives, or `'archive_title'`, `'archive_description'` and `'archive_image'` in code, which that tab starts from and can change. The title is a pattern, as the Archives pattern is, so `{site_name}` and the rest work in it. Left empty, the archive follows the Archives pattern with no description and the site's image, as before; later pages, and the archive in the second language, keep the pattern.

A type can have no archive of its own, for a site that lists its entries on a page it lays out itself, such as one page for two kinds of workshop: under Archive on the Content Types screen, The type's own list page set to None, or `'archive' => false` in code. Each entry keeps its page. The type's list address and its feed are then not found, in the second language too, and the list is left out of the sitemap, the menu editor, Settings → SEO → Archives and a static copy; an events type keeps its calendar file. Name the page that lists the entries, in Listed on this page instead or as `'archive' => '/workshops/'`, and an entry's breadcrumb, with the one in its structured data, goes by that page; with none named it goes from Home to the entry. A template that links to a type's list asks `Url::archiveOf($typeKey)`, which gives the archive, the page named, or null. Apart from this, no sitemap names an address that a rule under Tools → Redirects is written from.

A term's page can have its own search title too, under Search engines on the term's screen, for a taxonomy with a public address. It starts as the Term archives pattern and is a pattern itself, so `{site_name}` and the rest work in it; left as the pattern, the term follows Settings → SEO. It is the title of the term's first page and of its sharing tags; later pages, and its page in the second language, keep the pattern.

A type whose fields are the point, such as an event's date and place, can have its editor open on them, between the title and the text: Its fields → Above the text on the Content Types screen, or `'fields_position' => 'high'` in code; after the text is the default. A field group can be placed for itself, under Group settings in Structure → Field groups: High, after the title; Normal, after the text; or Side, in the column beside, one field to a row. A group that names none follows its type, each is drawn in its place on a phone as on a desk, and a term's screen and a settings page draw a group's fields after their own.

A type can take its own number of a taxonomy's terms, for its entries alone, over the taxonomy's own rule: How many terms an entry takes on the Content Types screen, beside each taxonomy on the type (Any number, At least one, Exactly one or No more than), or `'terms' => ['location' => ['min' => 1, 'max' => 1]]` in code, `min` 0 or 1 and `max` 1 to 99 or none. So a location can be required on events while a contact for the whole site has none. The editor refuses an entry that breaks it, in the rule's words, and so do its bulk edit, the API and every other way an entry's terms are set (`\Cms\Models\Term::setPostTerms()`).

An entry can be a Sample, to show a layout before the real content exists: choose Sample in its Status, or in a bulk edit. On a copy of the site that is not production, a sample entry is shown as a published one is, on its lists, at its address, in search, feeds and sitemaps, and sold if it is a product. In production and in a static copy it never is, and Tools → System health lists every one left, each a link to its editor, with a button that moves them all to the Trash; restored from there, an entry comes back Private. A site whose templates drew stand-in entries of their own can make them sample entries instead, and drop the templates' own rule for them. A page has no Sample.

A signed-in account sees its way into the admin on the public site: a bar at the top of each page with Edit this page, Edit this entry, Edit this term or Edit {a type's entries} on its list, and a pencil beside each entry a list prints, to that entry's editor, for an account that may change it. A whole-page theme prints the pencil beside an entry it lists with `<?= \Cms\Site\EditBar::pencil($post) ?>`, and the bar comes with `\Cms\SEO\Head::render()`, which every theme prints. Both go only into a page answered to a signed-in account, which is sent `no-store, private`: a visitor's page, one a cache keeps and the static copy hold no trace of either, and the bar's stylesheet and script name no address of the admin's. A site whose Content-Security-Policy asks for a nonce prints `<?= \Cms\Site\EditBar::head($nonce) ?>` in its head before the CMS's, as it hands Google's tags theirs.

## A site's own admin theme

The admin comes in four themes: Carton, which a new site uses, with ink chrome over paper pages and cream panels; Tuxedo; and Midnight and Pearl, Tuxedo's dark and light versions. Each user chooses theirs on their own account, and an administrator can set anyone's. Beside it, Corners is Square or Rounded, which rounds every card, panel, list, table, notice and dialog, every button and field, and the sidebar's rows, as pills; the rows inside a list or table, and the top bar, stay square. Corners are the account's own under every theme, and Square until it chooses Rounded.

Settings → Admin themes lists every theme the site has, those four included. Each can be edited, copied under a new name and deleted, except the one in use: the theme every account wears until it chooses its own, and wears again when the theme it chose is deleted. Use this theme puts another in use. The editor sets a theme's colours and its logos for light and dark backgrounds, beside a preview, and refuses a colour whose text would not read; a theme has no other setting, and whatever else its stylesheet holds is kept as written. A change to a theme the CMS ships is saved as the site's own file under that theme's key, `www/site/admin-themes/carton.css` for Carton, which is read over the theme as shipped and which updates never touch; a shipped theme the site deleted can be put back, as shipped, from the same screen. `php admin/bin/admin-theme.php` does each from a terminal: `create`, `duplicate`, `show`, `set`, `use`, `delete` and `put-back`.

A theme can also be written by hand, as one stylesheet, `www/site/admin-themes/<key>.css`, where `<key>` is lower-case letters, digits and dashes. Updates never touch it. Write it the way Tuxedo's blocks are written in `www/admin/assets/css/tokens/signature-styles.css`: a `:root[data-theme="<key>"]` block with every token, and a comment line `Name: <name>`. For a top bar and sidebar of their own colours, add a block scoped to `.nav-top` and one scoped to `.nav-rail`, `.sb`, `.entity-rail-col` and `.nav-drawer`, each setting every token Tuxedo's do. A font or picture it uses goes beside it, named by a relative path. Then check it:

```
php admin/bin/admin-theme.php check www/site/admin-themes/<key>.css
```

It must say READY. It then appears on every account's Admin theme, and on Settings → Branding, which also sets the site's logo (a version for light backgrounds and one for dark) for the admin's top bar, its sign-in pages and the top of every email, where it goes out as a picture every mail program shows: a PNG made of it, on a server with Imagick.

On the sign-in pages the logo, or the Site title, leads to the home page. Settings → Branding also keeps words of the site's own for them, shown under the logo, a web or email address in them a link; and a menu placed in Sign-in pages, a location every site has whatever its `config/menus.php` registers, is drawn under the form.

A site that offers only some of the themes names them in `config.php`, in the order the lists show them: `'admin_themes' => ['clientname', 'tuxedo']`. The first is the theme in use, unless Settings → Admin themes has put another of them in use: the theme of every account that has not chosen one, and of any account whose choice is no longer offered. `php admin/bin/admin-theme.php list` shows which are offered.

## Issues

Report a problem or ask for a change by opening an issue. Pull requests aren't taken for now.

## Reporting a security problem

Email support@silverservers.com rather than opening a public issue. Say which release you found it in and how to reproduce it.

## Third-party components

- **Inter** and **Fira Mono** fonts, under the SIL Open Font License 1.1. The licence, with each font's copyright, is beside the fonts: `www/assets/fonts/OFL.txt` and `www/admin/assets/fonts/OFL.txt`.
- **Icons** by Font Awesome ([fontawesome.com](https://fontawesome.com)), under CC BY 4.0.
- **FastRoute** (BSD-3-Clause) and **PHPMailer** (LGPL-2.1), with their licences in `admin/vendor/`.

## Licence

Soba CMS is free software: you can redistribute it and/or modify it under the terms of the GNU General Public License as published by the Free Software Foundation, either version 3 of the License, or (at your option) any later version.

It is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for more details. Its full text is in `LICENSE`, and in every installation at `admin/LICENSE`.

Copyright (C) 2026 SilverServers. The third-party components above keep their own licences.

The logo, with the rules for using it, is in Soba's brand kit at [sobacms.com/brand](https://sobacms.com/brand).
