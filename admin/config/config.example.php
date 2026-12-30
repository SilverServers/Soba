<?php

declare(strict_types=1);

/**
 * CMS Configuration
 *
 * Copy this file to config.php and fill in environment-specific values.
 * config.php is gitignored and must never be committed.
 */
return [

    // ----------------------------------------------------------------
    // Site
    // ----------------------------------------------------------------
    'base_url'   => 'https://example.com', // No trailing slash
    'app_env'    => 'development',                     // 'production' (or left out), 'development', or another name such as 'staging'
    'app_secret' => 'change-me-to-a-random-secret-string',

    // Behind a proxy or CDN (Cloudflare, a load balancer) every request
    // arrives from the proxy's address, so the attempt limit would lock out
    // the proxy — everyone at once. Name the proxy and the header it writes
    // the visitor's address into; the header is believed ONLY from these
    // addresses (Security\ClientIp). Leave both unset when there is no proxy.
    // 'trusted_proxies'      => ['173.245.48.0/20', '10.0.0.5'],
    // 'trusted_proxy_header' => 'CF-Connecting-IP',

    // How long somebody stays signed in without using the site, in seconds.
    // Default 7200 (2h). Sessions are kept in admin/sessions/, so this is the
    // limit whatever the server's own is.
    'session_lifetime' => 7200,

    // ----------------------------------------------------------------
    // Screens a role is granted (optional)
    //
    // Business details, Site text, Menus, Galleries and Redirects are
    // administrators' unless a role below is granted them here: `business`,
    // `words`, `menus`, `galleries` and `redirects`. A grant reaches its role
    // and every role above it, so editors' screens are shop managers' too.
    // Settings, Security and Users stay administrators'.
    // ----------------------------------------------------------------
    // 'grants' => ['editor' => ['business', 'words', 'menus', 'galleries', 'redirects']],

    // ----------------------------------------------------------------
    // Mail through Brevo (optional)
    //
    // Every message the CMS sends goes through Brevo's API instead of the
    // server's mail program or Settings → Email's SMTP server. It is sent
    // from the From address on Settings → Email, which Brevo must know as one
    // of the account's senders. The key is kept here and nowhere else.
    // ----------------------------------------------------------------
    // 'mail_transport' => 'brevo',
    // 'brevo_api_key'  => 'xkeysib-...',

    // ----------------------------------------------------------------
    // Mail through Microsoft 365 (optional)
    //
    // Every message the CMS sends goes out from one mailbox of the site's own
    // Microsoft 365, signed in as an app and not with the mailbox's password.
    // Each is in the mailbox's Sent Items. The From address is Settings →
    // Email's, or the mailbox when that is blank.
    //
    // In Microsoft Entra: register an app, whose overview gives the client and
    // tenant IDs; under API permissions add Microsoft Graph's Mail.Send, the
    // application permission, and grant an administrator's consent; under
    // Certificates & secrets make a client secret and copy its value, which is
    // shown once. A secret ends, after two years at most: put the next one
    // here before then, or mail stops and Settings → Email's test says why.
    // Mail.Send covers every mailbox there is until an Exchange administrator
    // limits the app to this one.
    // To set it from a shell with no secret in the command line or its
    // history, give the block's JSON on stdin:
    // php admin/bin/config.php set microsoft - --json
    // ----------------------------------------------------------------
    // 'mail_transport' => 'microsoft',
    // 'microsoft' => [
    //     'tenant_id'     => '00000000-0000-0000-0000-000000000000',
    //     'client_id'     => '00000000-0000-0000-0000-000000000000',
    //     'client_secret' => '…',
    //     'mailbox'       => 'office@example.com',
    // ],

    // ----------------------------------------------------------------
    // Mail through an SMTP server named here (optional)
    //
    // The server and its login kept in this file, which no backup holds,
    // and not on Settings → Email, which then says so and asks for neither.
    // A password saved there before is taken out of the database. The
    // From address is still Settings → Email's. `encryption` is tls
    // (STARTTLS, usually port 587), ssl (usually port 465) or '' for none.
    // To set it from a shell with no password in the command line or its
    // history, give the block's JSON on stdin:
    // php admin/bin/config.php set smtp - --json
    // ----------------------------------------------------------------
    // 'smtp' => [
    //     'host'       => 'smtp.example.com',
    //     'port'       => 587,
    //     'encryption' => 'tls',
    //     'username'   => 'site@example.com',
    //     'password'   => '…',
    // ],

    // ----------------------------------------------------------------
    // Mail kept, not sent (optional)
    //
    // For a staging copy or a development install: nothing is sent, and
    // every message the CMS would send is written to admin/logs/mail.log
    // instead, where any mail reader opens it. Settings → Email says so.
    // ----------------------------------------------------------------
    // 'mail_transport' => 'log',

    // ----------------------------------------------------------------
    // Form conversions the site sends itself (optional)
    //
    // For a site whose own header prints its Google tags: Settings → SEO →
    // Google stays empty and the CMS prints nothing of Google's, but each real
    // submission's conversion is carried to its form's after-sending page, for
    // the site's page to take with \Cms\Site\Google::conversion() and send.
    // ----------------------------------------------------------------
    // 'site_sends_conversions' => true,

    // ----------------------------------------------------------------
    // A list's page number (optional)
    //
    // Page 2 of an archive, a term's page or the front page's list is
    // ?page=2. A site whose own pages number their lists another way names
    // its parameter here, and the CMS's lists use it too: ?p=2.
    // ----------------------------------------------------------------
    // 'paging_parameter' => 'p',

    // ----------------------------------------------------------------
    // The admin themes the site offers (optional)
    //
    // Every theme is offered, Carton the default, unless they are named
    // here: then those alone, in this order, and the first is the theme of
    // every account that has not chosen one. A site's own theme is its file
    // name in www/site/admin-themes/, without .css.
    // ----------------------------------------------------------------
    // 'admin_themes' => ['clientname', 'tuxedo'],

    // ----------------------------------------------------------------
    // Icons in an entry's text (optional)
    //
    // A site whose theme loads an icon font writes an icon as an empty <i>
    // or <span> with the font's classes and aria-hidden="true". The classes
    // named here are kept on those two tags, a * standing for one or more
    // letters, digits, - or _; every other class, style or attribute still
    // goes. Without the key, <i> and <span> keep no attribute.
    // ----------------------------------------------------------------
    // 'icon_classes' => ['fa-solid', 'fa-regular', 'fa-brands', 'fa-*'],

    // ----------------------------------------------------------------
    // The largest file the library takes (optional)
    //
    // In megabytes: ten when left out, two thousand and forty-eight at most.
    // A file larger than the server takes in one request is sent in pieces,
    // so this is the site's own limit, not PHP's upload limit; the space on
    // the host's disk still is one.
    // ----------------------------------------------------------------
    // 'upload_max_mb' => 50,

    // ----------------------------------------------------------------
    // A copy of each backup off the server (optional)
    //
    // Backups are kept in admin/backups/, on this server, so they do not
    // survive it. Named here, S3-compatible storage (Amazon S3, Backblaze B2,
    // Wasabi and the like) takes a copy of each finished backup, and keeps
    // the newest `keep` of them (Tools → Backups' own number when left out).
    // The key needs to write, list and delete in the bucket. `prefix` is
    // where in the bucket, for a bucket that holds more than this site's.
    // `path_style` puts the bucket in the address's path rather than its
    // host, for storage reached at an address of its own. Tools → Backups
    // and System health say how each copy went (Site\BackupCopy).
    // ----------------------------------------------------------------
    // 'backup_copy' => [
    //     'endpoint' => 'https://s3.us-west-002.backblazeb2.com',
    //     'region'   => 'us-west-002',
    //     'bucket'   => 'example-backups',
    //     'key'      => 'the access key ID',
    //     'secret'   => 'the secret access key',
    //     'prefix'   => 'example.com/',
    //     'keep'     => 8,
    // ],
    //
    // Where the server's own backup, or somebody, already takes admin/backups/
    // off the server, say who: Tools → Backups and System health then say it
    // too, with no warning. It is a note, and starts no copy.
    // 'backup_copied_by' => "the server's nightly backup",

    // ----------------------------------------------------------------
    // Card payments, on Stripe's own page (optional)
    //
    // Named here, Settings → Shop offers Card: the customer pays on Stripe's
    // hosted page and comes back. The order is marked paid by Stripe's signed
    // webhook, or as the customer comes back, by the payment asked of Stripe
    // with the key, whichever is first (Commerce\Stripe). `mode` is test or
    // live, and each mode has its secret key and its webhook's signing
    // secret. Settings → Shop names the account the key belongs to, the last
    // event that arrived, and any payment no event has followed.
    //
    // In Stripe's dashboard, add an endpoint at
    // https://your-site/webhooks/stripe with API version 2026-11-18.endive,
    // the version every call names, sending checkout.session.completed,
    // checkout.session.async_payment_succeeded,
    // checkout.session.async_payment_failed and charge.refunded; a site with
    // rentals sends payment_intent.amount_capturable_updated,
    // payment_intent.succeeded and payment_intent.canceled as well. Settings
    // → Shop lists the ones this site needs.
    //
    // A restricted key (rk_test_…, rk_live_…) may stand in for a secret key,
    // with Checkout Sessions Write (checkout_session_write), PaymentIntents
    // Write (payment_intent_write), Charges Write (charge_write),
    // PaymentMethods Read (payment_method_read) and Accounts Read
    // (connected_account_read). Settings → Shop says what each is for.
    //
    // A site that adds a Content-Security-Policy needs form-action 'self'
    // https://checkout.stripe.com in it, or some browsers keep the
    // customer on the checkout when they press to pay. To set it from a
    // shell with no key in the command line or its history, give the
    // block's JSON on stdin: php admin/bin/config.php set stripe - --json
    // ----------------------------------------------------------------
    // 'stripe' => [
    //     'mode'                => 'test',
    //     'test_secret_key'     => 'sk_test_…',
    //     'test_webhook_secret' => 'whsec_…',
    //     'live_secret_key'     => 'sk_live_…',
    //     'live_webhook_secret' => 'whsec_…',
    // ],

    // ----------------------------------------------------------------
    // Modules (optional) — which optional parts of the CMS this site runs.
    // Every module is on unless switched off here. A switched-off module
    // answers 404 at its addresses and shows nowhere in the admin; its data
    // stays, so switching it back on restores it. Helpers\Modules lists them.
    // ----------------------------------------------------------------
    // 'modules' => [
    //     'pages'        => false,   // static pages and their /{slug} address
    //     'menus'        => false,   // Appearance → Menus and the menu API
    //     'search'       => false,   // the public /search
    //     'commerce'     => false,   // the shop: cart, checkout, orders, discount codes
    //     'appointments' => false,   // the Appointment field in the form builder
    //     'forms'        => false,   // forms, their inbox and the public submit address
    // ],

    // ----------------------------------------------------------------
    // Database (MySQL / MariaDB)
    // ----------------------------------------------------------------
    'db_host'    => '127.0.0.1',
    'db_name'    => 'cms',            // Production: update to prod DB name
    'db_user'    => 'YOUR_MYSQL_USER',
    'db_pass'    => 'YOUR_MYSQL_PASS',
    'db_charset' => 'utf8mb4',

];
