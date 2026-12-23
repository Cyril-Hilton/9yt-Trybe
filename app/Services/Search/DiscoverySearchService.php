<?php

namespace App\Services\Search;

use App\Http\Controllers\Public\PlacesDirectoryController;
use App\Services\News\NewsService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

final class DiscoverySearchService
{
    public function search(string $query): Collection
    {
        $query = Str::lower(trim($query));
        if (Str::length($query) < 2) return collect();
        $matches = function (string $text) use ($query): bool {
            $text = Str::lower($text);
            return collect(preg_split('/\s+/u', $query))->every(fn ($term) => str_contains($text, $term));
        };
        $pages = [
            ['home', 'Home', 'landing discover tonight'],
            ['events.index', 'Events', 'tickets concerts parties happening tonight'],
            ['events.calendar', 'Events calendar', 'dates schedule'],
            ['news.index', 'Entertainment news', 'music celebrity film television fashion runway trends headlines daily'],
            ['places.index', 'Places near you', 'explore locations bars clubs lounges restaurants hotels airbnb experiences nearby'],
            ['shop.index', 'Shop', 'products merchandise buy'],
            ['shop.cart', 'Shopping cart', 'basket checkout'],
            ['gallery.index', 'Gallery', 'photos pictures'],
            ['blog.index', 'Blog', 'articles guides stories'],
            ['organizers.index', 'Organizers', 'hosts promoters'],
            ['polls.index', 'Polls', 'vote voting contestants'],
            ['about', 'About', 'company information'],
            ['contact', 'Contact and support', 'help assistance support'],
            ['user.login', 'Attendee sign in', 'login account tickets'],
            ['organization.login', 'Organizer sign in', 'login host account'],
            ['staff.login', 'Ticket scanner sign in', 'scan qr check in staff'],
        ];
        foreach (['web' => 'user.', 'company' => 'organization.', 'admin' => 'admin.', 'staff' => 'staff.'] as $guard => $prefix) {
            if (!Auth::guard($guard)->check()) continue;
            foreach (Route::getRoutes() as $route) {
                $name = $route->getName();
                if ($guard === 'admin' && str_starts_with($name ?? '', 'admin.admins.') && !Auth::guard('admin')->user()->isSuperAdmin()) continue;
                if (!$name || !str_starts_with($name, $prefix) || !in_array('GET', $route->methods()) || str_contains($route->uri(), '{')) continue;
                if (preg_match('/logout|download|export|callback|verify|quick|sample/', $name)) continue;
                $label = Str::headline(str_replace('.', ' ', substr($name, strlen($prefix))));
                $label = preg_replace('/\s+Index$/', '', $label);
                $label = ['web'=>'Attendee', 'company'=>'Organizer', 'admin'=>'Admin', 'staff'=>'Staff'][$guard].' · '.$label;
                $pages[] = [$name, $label, str_replace(['.', '-'], ' ', $name).' manage dashboard create edit settings'];
            }
        }
        $results = collect($pages)->unique(fn ($p) => $p[0])->filter(fn ($p) => Route::has($p[0]) && $matches($p[1].' '.$p[2]))
            ->map(fn ($p) => ['id'=>$p[0], 'type'=>'page', 'title'=>$p[1], 'subtitle'=>'App feature', 'url'=>route($p[0]), 'image'=>null])->values();
        foreach (PlacesDirectoryController::AREAS as $slug => $name) {
            if ($matches($name.' Ghana places locations restaurants bars clubs hotels nearby explore')) {
                $results->push(['id'=>'area-'.$slug, 'type'=>'place', 'title'=>'Explore '.$name, 'subtitle'=>'Live nearby places for this area', 'url'=>route('places.area', $slug), 'image'=>null]);
            }
        }
        foreach (app(NewsService::class)->getLandingArticles() as $article) {
            if (!$matches(($article['title']??'').' '.($article['description']??'').' '.($article['source']??''))) continue;
            $url = $article['url'] ?? '';
            if (!in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) continue;
            $results->push(['id'=>'news-'.md5($url),'type'=>'news','title'=>$article['title'],'subtitle'=>($article['source']??'Publisher').' · Entertainment news','url'=>$url,'image'=>$article['image']??null]);
        }
        return $results->take(24)->values();
    }
}
