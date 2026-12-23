<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\Company;
use App\Models\Category;
use App\Models\ShopProduct;
use App\Models\Poll;
use App\Models\Article;
use App\Models\Contestant;
use App\Models\TeamMember;
use App\Models\Survey;
use App\Models\Conference;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use App\Services\Search\AiSearchService;

class SearchController extends Controller
{
    /**
     * Global search across all content types
     */
    public function index(Request $request)
    {
        $input = $request->input('q');
        $query = is_string($input) ? trim(mb_substr($input, 0, 120)) : '';
        $type = $request->input('type', 'all');

        if (empty($query)) {
            return view('search.results', [
                'query' => '',
                'events' => collect(),
                'companies' => collect(),
                'categories' => collect(),
                'products' => collect(),
                'polls' => collect(),
                'contestants' => collect(),
                'speakers' => collect(),
                'surveys' => collect(),
                'conferences' => collect(),
                'blogs' => collect(),
                'totalResults' => 0,
                'type' => $type,
                'suggestions' => [],
                'aiSearch' => null,
                'searchQuery' => '',
            ]);
        }

        // Search must remain instant even when the AI provider is slow or offline.
        $aiSearch = app(AiSearchService::class)->rewriteCached($query);
        $searchQuery = $aiSearch['corrected_query'] ?? $query;
        // Keep the user's actual words searchable even when a cached rewrite
        // chooses a broader synonym or changes a proper event name.
        $terms = array_values(array_unique(array_merge(
            $this->buildSearchTerms($query),
            $this->buildSearchTerms($searchQuery, $aiSearch['synonyms'] ?? []),
        )));

        // Normalize query for better matching
        $normalizedQuery = $this->normalizeQuery($searchQuery);
        $searchTerms = $this->getSearchTerms($searchQuery);

        // Search Events - comprehensive fuzzy search across all relevant fields
        $events = collect();
        $eventPhrases = array_values(array_unique(array_filter([$query, $searchQuery])));

        if ($type === 'all' || $type === 'events') {
            $events = Event::where('status', 'approved')
                ->where(function ($q) use ($eventPhrases) {
                    $this->applyPreciseEventSearch($q, ['title', 'summary', 'venue_name'], $eventPhrases);
                    $q->orWhereHas('categories', function ($cq) use ($eventPhrases) {
                        $this->applyPreciseEventSearch($cq, ['name', 'slug', 'description'], $eventPhrases);
                    });
                    $q->orWhereHas('company', function ($cq) use ($eventPhrases) {
                        $this->applyPreciseEventSearch($cq, ['name', 'description'], $eventPhrases);
                    });
                })
                ->with(['company:id,name', 'categories:id,name,slug'])
                ->orderByRaw('CASE WHEN LOWER(title) LIKE ? THEN 0 ELSE 1 END', ['%'.mb_strtolower(trim($query)).'%'])
                ->orderByRaw('CASE WHEN start_date >= ? THEN 0 ELSE 1 END', [now()])
                ->orderByRaw('CASE WHEN start_date >= ? THEN start_date END ASC', [now()])
                ->orderBy('start_date', 'desc')
                ->take($type === 'all' ? 12 : 24)
                ->get();
        }

        // Search Companies/Organizers - search name and description
        $companies = collect();
        if ($type === 'all' || $type === 'organizers') {
            $companies = Company::select(['id', 'name', 'slug', 'description', 'logo', 'website'])->where(function ($q) {
                    $q->where('is_suspended', false)
                      ->orWhereNull('is_suspended');
                })
                ->whereNotNull('slug')
                ->where('slug', '!=', '')
                ->where(function ($q) use ($terms) {
                    $this->applyTermSearch($q, ['name', 'description'], $terms);
                })
                ->withCount([
                    'events as events_count' => function ($q) {
                        $q->approved();
                    },
                ])
                ->latest()
                ->take($type === 'all' ? 6 : 12)
                ->get();
        }

        // Search Categories
        $categories = collect();
        if ($type === 'all' || $type === 'categories') {
            $categories = Category::where('is_active', true)
                ->where(function ($q) use ($terms) {
                    $this->applyTermSearch($q, ['name', 'description', 'slug'], $terms);
                })
                ->withCount('events')
                ->orderBy('order')
                ->take(12)
                ->get();
        }

        // Search Shop Products - extended to description
        $products = collect();
        if ($type === 'all' || $type === 'products') {
            $products = ShopProduct::where('status', 'approved')
                ->where('is_active', true)
                ->where(function ($q) use ($terms) {
                    $this->applyTermSearch($q, ['name', 'description', 'slug', 'category', 'color', 'size'], $terms);
                })
                ->latest()
                ->take($type === 'all' ? 8 : 16)
                ->get();
        }

        // Search Polls
        $polls = collect();
        if ($type === 'all' || $type === 'polls') {
            $polls = Poll::where('status', 'active')
                ->where(function ($q) use ($terms) {
                    $this->applyTermSearch($q, ['title', 'description', 'slug'], $terms);
                })
                ->with('company:id,name')
                ->withCount('contestants')
                ->latest()
                ->take($type === 'all' ? 6 : 12)
                ->get();
        }

        // Search Contestants
        $contestants = collect();
        if ($type === 'all' || $type === 'contestants') {
            try {
                $contestants = Contestant::where('status', 'active')
                    ->where(function ($q) use ($terms) {
                        $this->applyTermSearch($q, ['name', 'bio'], $terms);
                    })
                    ->whereHas('poll', function ($q) {
                        $q->where('status', 'active');
                    })
                    ->with('poll:id,title,slug')
                    ->orderBy('total_votes', 'desc')
                    ->take($type === 'all' ? 6 : 12)
                    ->get();
            } catch (\Exception $e) {
                // Skip contestants if there's an error
            }
        }

        // Search Speakers/Team Members
        $speakers = collect();
        if ($type === 'all' || $type === 'speakers') {
            $speakers = TeamMember::where('status', 'approved')
                ->where(function ($q) use ($terms) {
                    $this->applyTermSearch($q, ['full_name', 'title', 'role', 'job_description'], $terms);
                })
                ->take($type === 'all' ? 6 : 12)
                ->get();
        }

        // Search Surveys
        $surveys = collect();
        if ($type === 'all' || $type === 'surveys') {
            $surveys = Survey::where('status', 'active')
                ->where(function ($q) use ($terms) {
                    $this->applyTermSearch($q, ['title', 'description', 'slug'], $terms);
                })
                ->with('company:id,name')
                ->latest()
                ->take($type === 'all' ? 6 : 12)
                ->get();
        }

        // Search Conferences
        $conferences = collect();
        if ($type === 'all' || $type === 'conferences') {
            $conferences = Conference::where('status', 'active')
                ->where(function ($q) use ($terms) {
                    $this->applyTermSearch($q, ['title', 'description', 'venue', 'slug'], $terms);
                })
                ->with('company:id,name')
                ->withCount('registrations')
                ->latest('start_date')
                ->take($type === 'all' ? 6 : 12)
                ->get();
        }

        // Search Blog Articles
        $blogs = collect();
        if ($type === 'all' || $type === 'blogs') {
            $blogs = Article::where('type', 'blog')
                ->where('is_published', true)
                ->where(function ($q) use ($terms) {
                    $this->applyTermSearch($q, ['title', 'description', 'content', 'category'], $terms);
                })
                ->latest('published_at')
                ->take($type === 'all' ? 6 : 12)
                ->get();
        }

        $discoveryResults = $type === 'all' ? app(\App\Services\Search\DiscoverySearchService::class)->search($query) : collect();
        $totalResults = $discoveryResults->count() + $events->count() + $companies->count() + $categories->count()
            + $products->count() + $polls->count() + $contestants->count() + $speakers->count()
            + $surveys->count() + $conferences->count() + $blogs->count();

        // Generate suggestions if no results found
        $suggestions = [];
        if ($totalResults === 0) {
            $suggestions = $this->generateSuggestions($query);
        }

        // Aggregate result coverage without retaining anyone's search words.
        $searchGroups = [];
        foreach (['events' => $events, 'articles' => $blogs, 'organizers' => $companies,
            'shop' => $products, 'community' => $polls] as $group => $results) {
            if ($results->isNotEmpty()) {
                $searchGroups[] = $group;
            }
        }
        if ($categories->isNotEmpty() || $contestants->isNotEmpty() || $speakers->isNotEmpty()
            || $surveys->isNotEmpty() || $conferences->isNotEmpty()) {
            $searchGroups[] = 'community';
        }
        foreach ($discoveryResults as $result) {
            $group = match ($result['type'] ?? null) {
                'news' => 'news', 'place' => 'places', 'page' => 'features', default => null,
            };
            if ($group !== null) {
                $searchGroups[] = $group;
            }
        }
        $request->attributes->set('growth_search_outcome', [
            'empty' => $totalResults === 0, 'groups' => array_values(array_unique($searchGroups)),
        ]);

        // Return JSON for AJAX requests
        if ($request->ajax()) {
            return response()->json([
                'events' => $events,
                'companies' => $companies,
                'categories' => $categories,
                'products' => $products,
                'polls' => $polls,
                'contestants' => $contestants,
                'speakers' => $speakers,
                'surveys' => $surveys,
                'conferences' => $conferences,
                'discoveryResults' => $discoveryResults,
                'blogs' => $blogs,
                'totalResults' => $totalResults,
                'suggestions' => $suggestions,
            ]);
        }

        return view('search.results', [
            'query' => $query,
            'searchQuery' => $searchQuery,
            'aiSearch' => $aiSearch,
            'events' => $events,
            'companies' => $companies,
            'categories' => $categories,
            'products' => $products,
            'polls' => $polls,
            'contestants' => $contestants,
            'speakers' => $speakers,
            'surveys' => $surveys,
            'conferences' => $conferences,
            'discoveryResults' => $discoveryResults,
            'blogs' => $blogs,
            'totalResults' => $totalResults,
            'type' => $type,
            'suggestions' => $suggestions,
        ]);
    }

    /**
     * Quick search for autocomplete (AJAX only)
     */
    public function quickSearch(Request $request)
    {
        $input = $request->input('q', '');
        $query = is_string($input) ? trim(mb_substr($input, 0, 120)) : '';

        if ($query === '' || strlen($query) < 2) {
            return response()->json([
                'suggestions' => [],
            ]);
        }

        $suggestions = collect();
        $queryLower = strtolower($query);
        $isShortQuery = strlen($query) <= 2;
        $primaryTake = $isShortQuery ? 5 : 8;
        $secondaryTake = $isShortQuery ? 3 : 5;
        
        // Short single-word input can be broad; multi-word names must keep
        // every significant word so an artist is not buried in unrelated hits.
        $variations = $this->getFuzzyVariations($query);
        $likeAny = '%' . $query . '%';

        $suggestions = app(\App\Services\Search\DiscoverySearchService::class)->search($query)->take(10);

        // Get events with fuzzy logic
        try {
            $events = Event::where('status', 'approved')
                ->where(function ($q) use ($query) {
                    $this->applyPreciseEventSearch($q, ['title', 'venue_name'], [$query]);
                })
                ->select('id', 'title', 'slug', 'start_date', 'banner_image', 'venue_name')
                ->with('company:id,name')
                ->orderByRaw('CASE WHEN LOWER(title) LIKE ? THEN 0 ELSE 1 END', ['%'.mb_strtolower($query).'%'])
                ->latest('start_date')
                ->take($primaryTake)
                ->get()
                ->map(function ($event) {
                    return [
                        'type' => 'event',
                        'icon' => 'calendar',
                        'id' => $event->id,
                        'title' => $event->title,
                        'subtitle' => ($event->company->name ?? $event->venue_name ?? '') . ($event->start_date ? ' • ' . $event->start_date->format('M d') : ''),
                        'url' => route('events.show', $event->slug),
                        'image' => $event->banner_image ? $event->banner_url : null,
                    ];
                });
            $suggestions = $suggestions->concat($events);
        } catch (\Exception $e) { }

        // Get companies with fuzzy logic
        try {
            $companies = Company::select(['id', 'name', 'slug', 'description', 'logo', 'website'])->where(function ($q) {
                    $q->where('is_suspended', false)->orWhereNull('is_suspended');
                })
                ->whereNotNull('slug')
                ->where('slug', '!=', '')
                ->where(function ($q) use ($variations) {
                    foreach ($variations as $var) {
                        $q->orWhere('name', 'LIKE', "%{$var}%");
                    }
                })
                ->select('id', 'name', 'logo', 'slug')
                ->take($primaryTake)
                ->get()
                ->map(function ($company) {
                    return [
                        'type' => 'organizer',
                        'icon' => 'building',
                        'id' => $company->id,
                        'title' => $company->name,
                        'subtitle' => 'Organizer',
                        'url' => route('organizers.show', $company->slug),
                        'image' => $company->logo ? asset('storage/' . $company->logo) : null,
                    ];
                });
            $suggestions = $suggestions->concat($companies);
        } catch (\Exception $e) { }

        // Get categories
        try {
            $categories = Category::where('is_active', true)
                ->where(function ($q) use ($query) {
                        $q->where('name', 'LIKE', "%{$query}%");
                })
                ->select('id', 'name', 'slug')
                ->withCount('events')
                ->take($secondaryTake)
                ->get()
                ->map(function ($category) {
                    return [
                        'type' => 'category',
                        'icon' => 'tag',
                        'id' => $category->id,
                        'title' => $category->name,
                        'subtitle' => $category->events_count . ' events',
                        'url' => route('categories.show', $category->slug),
                    ];
                });
            $suggestions = $suggestions->concat($categories);
        } catch (\Exception $e) { }

        // Get products
        try {
            $products = ShopProduct::where('status', 'approved')
                ->where('is_active', true)
                ->where(function ($q) use ($query) {
                        $q->where('name', 'LIKE', "%{$query}%");
                })
                ->select('id', 'name', 'slug', 'image_path', 'price')
                ->take($secondaryTake)
                ->get()
                ->map(function ($product) {
                    return [
                        'type' => 'product',
                        'icon' => 'shopping-bag',
                        'id' => $product->id,
                        'title' => $product->name,
                        'subtitle' => 'GH₵ ' . number_format($product->price, 2),
                        'url' => route('shop.show', $product->slug),
                        'image' => $product->image_path ? asset('storage/' . $product->image_path) : null,
                    ];
                });
            $suggestions = $suggestions->concat($products);
        } catch (\Exception $e) { }

        // Add "see all results" action
        if ($suggestions->count() > 0) {
            $suggestions->push([
                'type' => 'action',
                'icon' => 'search',
                'id' => 0,
                'title' => 'See all results for "' . $query . '"',
                'subtitle' => 'Press Enter or click here',
                'url' => route('search', ['q' => $query]),
                'image' => null,
            ]);
        }

        return response()->json([
            'suggestions' => $suggestions->values(),
            'query' => $query,
        ]);
    }

    /**
     * Normalize query for better matching
     */
    private function normalizeQuery(string $query): string
    {
        return trim(strtolower($query));
    }

    /**
     * Get individual search terms
     */
    private function getSearchTerms(string $query): array
    {
        $terms = explode(' ', $query);
        return array_filter($terms, fn($term) => strlen(trim($term)) >= 2);
    }

    /**
     * Build expanded search terms (query + synonyms + fuzzy)
     */
    private function buildSearchTerms(string $query, array $synonyms = []): array
    {
        $terms = array_merge(
            [$query],
            $this->getSearchTerms($query),
            $synonyms,
            $this->getFuzzyVariations($query)
        );

        $terms = array_values(array_filter(array_map(function ($term) {
            $term = trim((string) $term);
            return strlen($term) >= 2 ? $term : null;
        }, $terms)));

        $terms = array_values(array_unique($terms));

        return array_slice($terms, 0, 14);
    }

    private function applyTermSearch($query, array $columns, array $terms): void
    {
        if (empty($terms)) {
            return;
        }

        $query->where(function ($q) use ($columns, $terms) {
            foreach ($terms as $term) {
                $like = '%' . $term . '%';
                $q->orWhere(function ($sub) use ($columns, $like) {
                    foreach ($columns as $column) {
                        $sub->orWhere($column, 'LIKE', $like);
                    }
                });
            }
        });
    }

    /** Match the full phrase or all its words, including title + venue searches. */
    private function applyPreciseEventSearch($query, array $columns, array $phrases): void
    {
        $query->where(function ($matches) use ($columns, $phrases) {
            foreach ($phrases as $phrase) {
                $phrase = trim((string) $phrase);
                if ($phrase === '') {
                    continue;
                }
                $matches->orWhere(function ($candidate) use ($columns, $phrase) {
                    foreach ($columns as $column) {
                        $candidate->orWhere($column, 'LIKE', '%'.$phrase.'%');
                    }
                });
                $words = array_values(array_unique(array_filter(
                    preg_split('/[\s\p{P}\p{S}]+/u', $phrase) ?: [],
                    fn ($word) => mb_strlen($word) >= 2,
                )));
                if (count($words) < 2 || count($words) > 8) {
                    continue;
                }
                $matches->orWhere(function ($allWords) use ($columns, $words) {
                    foreach ($words as $word) {
                        $allWords->where(function ($oneWord) use ($columns, $word) {
                            foreach ($columns as $column) {
                                $oneWord->orWhere($column, 'LIKE', '%'.$word.'%');
                            }
                        });
                    }
                });
            }
        });
    }

    /**
     * Create fuzzy variations of search query for better matching
     * Handles cases like "ZAAMA DISCO" matching "ZAAMADISCO"
     */
    private function getFuzzyVariations(string $query): array
    {
        $variations = [];
        $query = strtolower(trim($query));

        // Original query
        $variations[] = $query;

        // Remove all spaces
        $noSpaces = str_replace(' ', '', $query);
        if ($noSpaces !== $query) {
            $variations[] = $noSpaces;
        }

        // Remove special characters
        $alphanumeric = preg_replace('/[^a-z0-9]/', '', $query);
        if ($alphanumeric && $alphanumeric !== $query && $alphanumeric !== $noSpaces) {
            $variations[] = $alphanumeric;
        }

        // Split and get individual words
        $words = preg_split('/[\s\-_]+/', $query);
        foreach ($words as $word) {
            if (strlen($word) >= 3) {
                $variations[] = $word;
            }
        }

        return array_unique(array_filter($variations));
    }

    /**
     * Build a fuzzy search query that matches variations
     */
    private function buildFuzzyQuery($eloquentQuery, string $column, string $searchQuery)
    {
        $variations = $this->getFuzzyVariations($searchQuery);

        $eloquentQuery->where(function($q) use ($column, $variations) {
            foreach ($variations as $variation) {
                // Standard LIKE search
                $q->orWhereRaw("LOWER({$column}) LIKE ?", ["%{$variation}%"]);
                // Also search with spaces removed from database value
                $q->orWhereRaw("LOWER(REPLACE({$column}, ' ', '')) LIKE ?", ["%{$variation}%"]);
            }
        });

        return $eloquentQuery;
    }

    /**
     * Generate suggestions when no results found
     */
    private function generateSuggestions(string $query): array
    {
        $suggestions = [];

        // Try to find similar content using partial matching
        $terms = $this->getSearchTerms($query);

        foreach ($terms as $term) {
            if (strlen($term) < 3) continue;

            // Find similar events - search ALL
            $similarEvents = Event::where('status', 'approved')->where(function ($q) use ($term) {
                    $q->where('title', 'LIKE', "%{$term}%")
                      ->orWhere('summary', 'LIKE', "%{$term}%");
                })
                ->select('title')
                ->take(2)
                ->pluck('title')
                ->toArray();

            foreach ($similarEvents as $title) {
                $suggestions[] = [
                    'type' => 'event',
                    'text' => $title,
                    'url' => route('search', ['q' => $title]),
                ];
            }

            // Find similar categories
            $similarCategories = Category::where('is_active', true)
                ->where('name', 'LIKE', "%{$term}%")
                ->select('name', 'slug')
                ->take(2)
                ->get();

            foreach ($similarCategories as $category) {
                $suggestions[] = [
                    'type' => 'category',
                    'text' => $category->name,
                    'url' => route('events.index', ['category' => $category->slug]),
                ];
            }
        }

        // Get popular searches / trending content as fallback suggestions
        if (empty($suggestions)) {
            $popularEvents = Event::where('status', 'approved')->orderBy('views_count', 'desc')
                ->select('title')
                ->take(3)
                ->pluck('title')
                ->toArray();

            foreach ($popularEvents as $title) {
                $suggestions[] = [
                    'type' => 'popular',
                    'text' => $title,
                    'url' => route('search', ['q' => $title]),
                ];
            }

            $popularCategories = Category::where('is_active', true)
                ->withCount('events')
                ->orderBy('events_count', 'desc')
                ->select('name', 'slug')
                ->take(3)
                ->get();

            foreach ($popularCategories as $category) {
                $suggestions[] = [
                    'type' => 'category',
                    'text' => $category->name,
                    'url' => route('events.index', ['category' => $category->slug]),
                ];
            }
        }

        // Remove duplicates and limit
        $suggestions = collect($suggestions)->unique('text')->take(6)->values()->toArray();

        return $suggestions;
    }
}
