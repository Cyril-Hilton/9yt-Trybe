<?php
namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Http\Controllers\NearbyVenuesController;
use App\Services\SEO\CityEventGuideCatalog;
use Illuminate\Http\Request;

class PlacesDirectoryController extends Controller
{
    public const AREAS = ['accra'=>'Accra','north-legon'=>'North Legon','haatso'=>'Haatso','kumasi'=>'Kumasi','takoradi'=>'Takoradi','cape-coast'=>'Cape Coast'];

    public function index(Request $request, ?string $area = null)
    {
        if ($area === null) return view('public.places.index', ['areas'=>self::AREAS,'area'=>null,'label'=>'Ghana','places'=>[],'provider'=>null,'unavailable'=>false,
            'cityGuides'=>array_slice(app(CityEventGuideCatalog::class)->entries(), 0, 60)]);
        abort_unless(isset(self::AREAS[$area]), 404);
        $controller = app(NearbyVenuesController::class);
        $resolved = $controller->resolveLocation(Request::create('/api/discovery-location', 'GET', ['q'=>self::AREAS[$area].', Ghana']))->getData(true);
        $data = [];
        if (isset($resolved['latitude'], $resolved['longitude'])) {
            $data = $controller->searchNearby(Request::create('/api/nearby-venues','GET',[
                'lat'=>$resolved['latitude'],'lng'=>$resolved['longitude'],'category'=>'all','radius'=>5000,
            ]))->getData(true);
        }
        $unavailable = !isset($data['places']) || !empty($data['error']);
        $response = response()->view('public.places.index', [
            'areas'=>self::AREAS,'area'=>$area,'label'=>self::AREAS[$area],
            'places'=>$data['places']??[],'provider'=>$data['provider']??null,'unavailable'=>$unavailable,
        ], $unavailable ? 503 : 200);
        $response->headers->set('Cache-Control','private, no-store');
        if ($unavailable) { $response->headers->set('Retry-After','300');$response->headers->set('X-Robots-Tag','noindex'); }
        return $response;
    }
}
