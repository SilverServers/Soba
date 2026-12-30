<?php

declare(strict_types=1);

namespace Cms\Controllers\Public;

use Cms\Auth\Auth;
use Cms\Helpers\Template;
use Cms\Models\Page;
use Cms\Models\Meta;
use Cms\SEO\Head;
use Cms\SEO\Schema;
use Cms\SEO\Breadcrumbs;

class PageController
{
    public function show(array $vars = []): void
    {
        // A PAGE IS ASKED FOR BY ITS ADDRESS: the part of each page above it,
        // then its own (`Page::pathOf()`). A slug names one page in its
        // language, so the last part finds it, and what came before that part
        // is checked once the page is known to be the visitor's to see.
        $asked = trim((string) ($vars['path'] ?? $vars['slug'] ?? ''), '/');
        $page  = Page::findBySlug(substr($asked, (int) strrpos('/' . $asked, '/')));

        if ($page === null) {
            Template::notFound();
            return;
        }

        // Private: require login
        // ENDED, its unpublish date come, is private to a visitor. Either opens
        // for whoever has its share link while that works (`Content\Share`).
        if (($page['status'] === 'private' || \Cms\Models\Post::hasEnded($page)) && !Auth::check()
            && !\Cms\Content\Share::grants('page', (int) $page['id'])) {
            Template::notFound();
            return;
        }

        // IT HAS ONE ADDRESS. Asked for at another that ends in its own part,
        // the one it had before it was put under a page, or under a page it
        // has since left, a visitor is sent to where it is, query and all.
        // Only now, after the page is known to be theirs to see: a private
        // page is not found at any of them. Compared without case, as the
        // database found it, so an address that differs only so is served as
        // it was and cannot send a visitor round (`Url::settle()` says why).
        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if (($method === 'GET' || $method === 'HEAD')
            && mb_strtolower(rawurldecode($asked)) !== mb_strtolower(\Cms\Helpers\Url::pageTrail($page))) {
            $query = (string) ($_SERVER['QUERY_STRING'] ?? '');
            http_response_code(301);
            header('Location: ' . \Cms\Helpers\Url::pageOf($page) . ($query !== '' ? '?' . $query : ''));
            return;
        }

        // The page exists — so the other ending of its address 301s here now, and
        // not before: a 404 stays a 404 (`Url::settle()`).
        \Cms\Helpers\Url::settle();

        // Password protected: check session or POST
        if ($page['status'] === 'password') {
            $sessionKey = 'password_unlocked_' . $page['id'];
            if (!empty($_POST['content_password'])) {
                if (\Cms\Auth\Password::verify($_POST['content_password'], $page['password_hash'] ?? '')) {
                    \Cms\Security\Session::ensure();   // a visitor's first session: the page is unlocked for it
                    $_SESSION[$sessionKey] = true;
                } else {
                    $passwordError = true;
                }
            }
            if (empty($_SESSION[$sessionKey])) {
                $pageTitle = $page['title'];

                // THE GATE HAS A TITLE AND IS NOT INDEXABLE. `base.php` builds
                // its <head> from `Head`, so without `Head::set()` on this path
                // a password-protected page would render `<title></title>`: a
                // blank browser tab, a blank bookmark, and a blank entry in
                // every history list.
                //
                // `noindex` matters more. Without it the default is
                // `index, follow`, so a search engine is invited to index the
                // LOCK SCREEN of protected content — putting the page's title
                // into public results for a page whose whole point is that it is
                // not public. Also `nofollow`: there is nothing behind the form
                // for a crawler to reach, and the links in the site chrome are
                // reachable from every other page anyway.
                \Cms\SEO\Head::set([
                    'title'     => $page['title'],
                    'robots'    => 'noindex, nofollow',
                    'canonical' => \Cms\Helpers\Url::pageOf($page),
                ]);

                ob_start();
                require Template::locate('password-form.php');
                $pageContent = ob_get_clean();
                require Template::locate('base.php');
                return;
            }
        }

        // ── FOR MEMBERS (`Members\Access::mayRead()`) ──────────────────────
        // Anyone it is not open to is told how to get in (`Members\Gate`); for
        // those it is, it is never indexed and never kept by a cache.
        $forMembers = $page['status'] === 'members';
        if ($forMembers && !\Cms\Members\Access::mayRead($page)) {
            \Cms\Members\Gate::draw($page, \Cms\Helpers\Url::pageOf($page));
            return;
        }
        if ($forMembers) {
            \Cms\Http\Cache::noStore(true);
        }

        // UNLISTED: read by anyone with its address, and offered to no search
        // engine, in a header as well as in its head, so a whole-page theme
        // that prints no robots tag says it all the same.
        $unlisted = $page['status'] === \Cms\Models\Post::UNLISTED;
        if ($unlisted && !headers_sent()) {
            header('X-Robots-Tag: noindex, nofollow');
        }

        $navPages  = [];
        $pageTitle = $page['title'];

        // SEO
        $tokens = Head::globalTokens();
        $tokens['title'] = $page['title'];
        $title = Head::buildTitle(Head::titlePattern('page'), $tokens);

        $canonical = \Cms\Helpers\Url::pageOf($page);

        // THE PAGE'S OWN TITLE AND DESCRIPTION, variables and all. The Search
        // engines panel edits both as pills, so `{title}` or
        // `{sep}` typed there resolves here exactly as the pattern's do; an
        // empty title is one left on the pattern (`Head::ownTitle()`).
        $seoTitle = trim((string) ($page['seo_title'] ?? ''));
        $seoDesc  = Head::buildTitle(trim((string) ($page['meta_description'] ?? '')), $tokens);
        // AN EMPTY DESCRIPTION IS THE PAGE'S SUMMARY, as an entry's is its
        // excerpt (`Head::forEntry()`): prose, so its braces stay as written.
        if ($seoDesc === '') {
            $seoDesc = trim((string) ($page['excerpt'] ?? ''));
        }

        // THE FEATURED IMAGE IS THE SOCIAL PREVIEW, exactly as it is for an
        // entry (PostController::show). It was collected by the Pages form,
        // stored on the row, and then read by nothing at all — so the admin
        // shipped a picker whose only effect was a sentence underneath it
        // saying it had no effect. `Head` has supported `og_image` since it was
        // written; only the call site was missing.
        $ogImage = '';
        if (!empty($page['featured_image_id'])) {
            $ogImage = \Cms\Models\Media::getUrl((int) $page['featured_image_id']);
        }

        // HOME, EACH PAGE ABOVE IT, THEN ITSELF. A page above it that a
        // visitor cannot open (private, in the trash, its dates gone) is left
        // out, as is an Unlisted one, which no page names, and the front
        // page's own Page, which Home already is.
        $breadcrumbItems = [['label' => \Cms\Site\Words::of('home'), 'url' => \Cms\Helpers\Url::home()]];
        foreach (Page::above($page) as $above) {
            $aboveUrl = \Cms\Helpers\Url::pageOf($above);
            if (in_array((string) $above['status'], ['published', 'password', 'members'], true)
                && !\Cms\Models\Post::hasEnded($above) && $aboveUrl !== $breadcrumbItems[0]['url']) {
                $breadcrumbItems[] = ['label' => $above['title'], 'url' => $aboveUrl];
            }
        }
        $breadcrumbItems[] = ['label' => $page['title'], 'url' => $canonical];
        Breadcrumbs::set($breadcrumbItems);

        $graph   = Schema::siteWide();
        $graph[] = Schema::forEntry('WebPage', $page, [], ['url' => $canonical, 'description' => (string) $seoDesc]);
        $graph[] = Schema::breadcrumbList($breadcrumbItems);

        Head::set([
            'title'       => $seoTitle !== '' ? Head::buildTitle($seoTitle, $tokens) : $title,
            'description' => $seoDesc,
            'canonical'   => $canonical,
            // The page and its translation, both on the site (`Content\Translation`).
            'alternates'  => \Cms\Content\Translation::versions('pages', $page, static fn (array $row): string => \Cms\Helpers\Url::pageOf($row)),
            'og_image'    => $ogImage,
            'og_type'     => 'website',
            'schema_json' => Schema::encode($graph),
        ] + ($forMembers || $unlisted ? ['robots' => 'noindex, nofollow'] : []));

        ob_start();
        require Template::locate('page.php');
        $pageContent = ob_get_clean();
        require Template::locate('base.php');
    }
}
