<?php
$config = json_decode('{"horizon_days":1095,"max_events_per_source":200,"sources":{"afrofuture-com":{"enabled":true,"fetch_enabled":false,"name":"AfroFuture","url":"https://www.afrofuture.com/events","format":"json","official":true,"verified_at":"2026-12-06T15:00:00Z","auto_publish":true,"allowed_hosts":["www.afrofuture.com"],"ticket_hosts":["cmg.hustlesasa.shop"],"artwork_hosts":["cdn.prod.website-files.com"]},"amplehouse-net":{"enabled":true,"fetch_enabled":false,"name":"amplehouse.net","url":"https://amplehouse.net/storyfest","format":"json","official":true,"verified_at":"2026-12-06T15:00:00Z","auto_publish":true,"allowed_hosts":["amplehouse.net"],"ticket_hosts":[],"artwork_hosts":["amplehouse.net"]},"bhimfestival-com":{"enabled":true,"fetch_enabled":false,"name":"BHIM Festival","url":"https://www.bhimfestival.com/news","format":"json","official":true,"verified_at":"2026-12-06T15:00:00Z","auto_publish":true,"allowed_hosts":["www.bhimfestival.com"],"ticket_hosts":["www.veetickets.com"],"artwork_hosts":["res.cloudinary.com"]},"eventbrite-co-uk":{"enabled":true,"fetch_enabled":false,"name":"eventbrite.co.uk","url":"https://www.eventbrite.co.uk/e/ghana-property-lifestyle-expo-2026-accra-edition-tickets-1996905959480","format":"json","official":true,"verified_at":"2026-12-06T15:00:00Z","auto_publish":true,"allowed_hosts":["www.eventbrite.co.uk"],"ticket_hosts":["www.eventbrite.co.uk"],"artwork_hosts":["cdn.evbuc.com"]},"live-gyakie-com":{"enabled":true,"fetch_enabled":false,"name":"live.gyakie.com","url":"https://live.gyakie.com/accra-2026","format":"json","official":true,"verified_at":"2026-12-06T15:00:00Z","auto_publish":true,"allowed_hosts":["live.gyakie.com"],"ticket_hosts":[],"artwork_hosts":["live.gyakie.com"]},"reffaawards-com":{"enabled":true,"fetch_enabled":false,"name":"reffaawards.com","url":"https://reffaawards.com/","format":"json","official":true,"verified_at":"2026-12-06T15:00:00Z","auto_publish":true,"allowed_hosts":["reffaawards.com"],"ticket_hosts":[],"artwork_hosts":["metrotvonline.com"]},"thepolobeachclub-com":{"enabled":true,"fetch_enabled":true,"name":"Polo Beach Club","default_timezone":"Africa/Accra","default_country_code":"GH","url":"https://www.thepolobeachclub.com/events/","format":"jsonld","official":true,"verified_at":"2026-12-06T15:00:00Z","auto_publish":true,"allowed_hosts":["www.thepolobeachclub.com"],"ticket_hosts":["www.thepolobeachclub.com"],"artwork_hosts":["www.thepolobeachclub.com","egotickets-core-cdn.s3.eu-north-1.amazonaws.com","firebasestorage.googleapis.com","dice-media.imgix.net"]},"therevivalconcert-com":{"enabled":true,"fetch_enabled":false,"name":"therevivalconcert.com","url":"https://therevivalconcert.com/","format":"json","official":true,"verified_at":"2026-12-06T15:00:00Z","auto_publish":true,"allowed_hosts":["therevivalconcert.com"],"ticket_hosts":["tickets.therevivalconcert.com"],"artwork_hosts":["tickets.therevivalconcert.com"]},"zaamadisco-com":{"enabled":true,"fetch_enabled":false,"name":"zaamadisco.com","url":"https://www.zaamadisco.com/","format":"json","official":true,"verified_at":"2026-12-06T15:00:00Z","auto_publish":true,"allowed_hosts":["www.zaamadisco.com"],"ticket_hosts":[],"artwork_hosts":["www.zaamadisco.com"]},"newmorning-paris":{"enabled":true,"fetch_enabled":true,"name":"New Morning \\u2014 official Paris programme","url":"https://www.newmorning.com/","format":"jsonld","official":true,"verified_at":"2026-12-06T00:00:00Z","default_timezone":"Europe/Paris","default_country_code":"FR","auto_publish":true,"allowed_hosts":["www.newmorning.com"],"ticket_hosts":["www.newmorning.com"],"artwork_hosts":["www.newmorning.com"]},"vortex-london":{"enabled":true,"fetch_enabled":true,"name":"vortex-london","url":"https://www.vortexjazz.co.uk/events/?ical=1","format":"ics","official":true,"verified_at":"2026-12-06T15:58:34.070155+00:00","default_timezone":"Europe/London","default_country_code":"GB","auto_publish":true,"allowed_hosts":["www.vortexjazz.co.uk"],"ticket_hosts":["www.vortexjazz.co.uk","www.universe.com"],"artwork_hosts":["www.vortexjazz.co.uk"],"adapter_note":"Live secure fetch/parse/normalize verified40 announcements, zero review issues. Native ICSUID is external identity.","default_city":"London","default_venue_name":"Vortex Jazz Club"},"atrane-berlin":{"enabled":true,"fetch_enabled":true,"name":"atrane-berlin","url":"https://a-trane.de/programm/","format":"eventon","official":true,"verified_at":"2026-12-06T15:58:34.080695+00:00","default_timezone":"Europe/Berlin","default_country_code":"DE","auto_publish":true,"allowed_hosts":["a-trane.de"],"ticket_hosts":["a-trane.de"],"artwork_hosts":["a-trane.de"],"adapter_note":"Live securefetch/parse/normalize verified49 accepted announcements;18 excluded for explicit review (overlong fields8,closure notices8,DSToffsetconflicts2). Do not silently correct published offsets.","default_city":"Berlin","exclude_patterns":["~HEUTE GESCHLOSSEN|TODAY CLOSED~iu"]},"oaf-sydney":{"enabled":true,"fetch_enabled":true,"name":"Oxford Art Factory \\u2014 official venue-linked ticket feed","url":"https://www.moshtix.com.au/mosh2/rss/GenerateFeed.aspx?feedCode=638494711715045124","format":"moshtix","official":true,"verified_at":"2026-12-06T15:58:34.089465+00:00","default_timezone":"Australia/Sydney","default_country_code":"AU","auto_publish":true,"allowed_hosts":["www.moshtix.com.au"],"ticket_hosts":["www.moshtix.com.au"],"artwork_hosts":["www.moshtix.com.au"],"adapter_note":"Live secure fetch/parse/normalize verified56 announcements, zero review issues. Source feed is publicly embedded by official venue.","default_city":"Sydney"},"horseshoe-toronto":{"enabled":true,"fetch_enabled":false,"name":"Horseshoe Tavern \\u2014 official Toronto calendar","url":"https://horseshoetavern.com/","format":"json","official":true,"verified_at":"2026-12-06T15:59:44.582692+00:00","default_timezone":"America/Toronto","default_country_code":"CA","auto_publish":true,"allowed_hosts":["horseshoetavern.com"],"ticket_hosts":["tixr.com"],"artwork_hosts":["cdn.prod.website-files.com"],"adapter_note":"Event JSON-LD dates plus matching same-card poster, booking link and explicitly labelled door time. Generic JSON-LD venue OG image must be discarded. End times are unannounced; date-only end preserved with TBC flag."},"passa-live":{"creator_urls":["https://passa.live/creator/bloom-bar"],"enabled":true,"fetch_enabled":true,"name":"Passa official Accra ticket announcements","url":"https://passa.live/discover","pages":["https://passa.live/drop/amapiano-in-the-dark","https://passa.live/drop/back-outside","https://passa.live/drop/bloom-day-party","https://passa.live/drop/gen-z-takeover-christmas-morning-party","https://passa.live/drop/gen-z-takeover-december-2-remember","https://passa.live/drop/heatwave","https://passa.live/drop/here-for-december-2026","https://passa.live/drop/oba","https://passa.live/drop/soundcity-returns","https://passa.live/drop/the-piano-republic-copy","https://passa.live/drop/tyler-icu"],"format":"jsonld","default_timezone":"Africa/Accra","default_country_code":"GH","default_city":"Accra","default_region":"Greater Accra","official":true,"verified_at":"2026-12-06","auto_publish":true,"allowed_hosts":["passa.live"],"ticket_hosts":["passa.live"],"artwork_hosts":["qadtgqnjxkknqcgefsdn.supabase.co"],"merge_note":"Existingsource: append these verifiedpages to existingpages, do not overwrite existingpages."},"dancingmachineep-com":{"enabled":true,"fetch_enabled":false,"name":"D-Black and E.L official artist announcements","url":"https://dancingmachineep.com/tickets","format":"json","official":true,"auto_publish":true,"verified_at":"2026-12-06T16:25:44.688120+00:00","allowed_hosts":["dancingmachineep.com"],"ticket_hosts":["dancingmachineep.com"],"artwork_hosts":["dancingmachineep.com"]},"gplus-accra-public":{"enabled":true,"fetch_enabled":true,"name":"G+ Nightclub \\u2014 official public programme","url":"https://tickets.gplusnightclub.com/","format":"gplus-public","official":true,"verified_at":"2026-12-06T00:00:00Z","auto_publish":true,"default_timezone":"Africa/Accra","default_country_code":"GH","default_city":"Accra","allowed_hosts":["tickets.gplusnightclub.com","gplusnightclub.com"],"ticket_hosts":["tickets.gplusnightclub.com","gplusnightclub.com"],"artwork_hosts":["media.gplusnightclub.com"]},"veetickets-accra":{"enabled":true,"fetch_enabled":true,"name":"veetickets-accra","url":"https://www.veetickets.com/","format":"veetickets-public","official":true,"verified_at":"2026-12-06","default_timezone":"Africa/Accra","default_country_code":"GH","default_city":"Accra","auto_publish":true,"allowed_hosts":["www.veetickets.com"],"ticket_hosts":["www.veetickets.com"],"artwork_hosts":["res.cloudinary.com"],"adapter_note":"Bounded official Next.js serverprogramme adapter; published stable_id retained. Exact BHIM2026 currentlivealias and CREATIVE CONVOS finishconflict held forreview. No arbitraryembedded URLfetch, no recurrenceinference.","exclude_patterns":["~^(?:BHIM Festival 2026|CREATIVE CONVOS)$~iu"]},"egotickets-accra":{"enabled":true,"fetch_enabled":true,"name":"egotickets-accra","url":"https://egotickets.com/events?city=accra&country=gh","format":"egotickets-public","official":true,"verified_at":"2026-12-06","default_timezone":"Africa/Accra","default_country_code":"GH","default_city":"Accra","auto_publish":true,"allowed_hosts":["egotickets.com"],"ticket_hosts":["egotickets.com"],"artwork_hosts":["egotickets-core-cdn.s3.eu-north-1.amazonaws.com"],"adapter_note":"Bounded same-origin linked pagination, exact Event JSON-LD/cardflyer + primaryICSUID/date corroboration. Remaining page/detail progress resumes nextpass; no Weeklybadge expansion. Reviewed currentduplicatealiases/dateconflicts excluded by exactsourceidentity, not by broad title patterns. Enabled source uses no datefilter, following up to100 explicitlylinked pages across announced futuremonths;3pages/pass deadline remains.","excluded_event_ids":["egotickets.com-67991","egotickets.com-68736","egotickets.com-69215","egotickets.com-69322","egotickets.com-70451","egotickets.com-70668","egotickets.com-70805","egotickets.com-70816","egotickets.com-71278","egotickets.com-71288","egotickets.com-71374","egotickets.com-71442","egotickets.com-71477","egotickets.com-71483","egotickets.com-71484","egotickets.com-71485","egotickets.com-71486","egotickets.com-71593"]},"mood-weekly":{"enabled":true,"fetch_enabled":true,"name":"MOOD Bar Accra \\u2014 reviewed weekly programme","url":"https://moodbaraccra.com/","format":"json","programme_adapter":"mood-weekly-reviewed-v1","programme_fingerprint":"29ba8ac5a4584f9587c80c8475e402d1b7157bc23448fa7fbedb5527fbe68862","official":true,"auto_publish":true,"verified_at":"2026-12-06","allowed_hosts":["moodbaraccra.com"],"artwork_hosts":["moodbaraccra.com"],"ticket_hosts":["wa.me"],"default_timezone":"Africa/Accra","default_country_code":"GH","default_city":"Accra"},"shoobs-enzo":{"enabled":true,"fetch_enabled":false,"name":"Shoobs official ENZO ticket announcement","url":"https://shoobs.com/events/186570/december-in-ghana-enzo-kwabena-kwabena-smoove-ldn-accra-ghana","format":"json","official":true,"auto_publish":true,"verified_at":"2026-12-06","allowed_hosts":["shoobs.com"],"ticket_hosts":["shoobs.com"],"artwork_hosts":["assets.shoobs.com"],"adapter_note":"Manual reviewed announcement. Page EventJSON-LD description hasliteralnewlines; dates/venue/image read directly withno execution, browservisible exactdatecorroborates. No claim genericJSON-LDrefreshworks."},"tacoma-ago-official":{"enabled":true,"fetch_enabled":true,"name":"Tacoma AGO official calendar","url":"https://tacomaago.org/events.ics","format":"ics","official":true,"auto_publish":true,"verified_at":"2026-12-14","allowed_hosts":["tacomaago.org"],"ticket_hosts":["tacomaago.org"],"artwork_hosts":["tacomaago.org"],"default_timezone":"America/Los_Angeles","default_country_code":"US","organizer_calendar":true,"adapter_note":"Official Tacoma AGO calendar page explicitly links this ICS feed. Physical-location, same-origin announcement URLs only. Two reviewed private/member announcements excluded by exact UID.","excluded_event_ids":["930@tacomaago.org","956@tacomaago.org"]},"kecskemet-symphony-official":{"enabled":true,"fetch_enabled":true,"name":"Kecskemét Symphony Orchestra official concerts","url":"https://kecskemetsymphony.com/?kszz_ics=all&lang=en","format":"ics","official":true,"auto_publish":true,"verified_at":"2026-12-14","allowed_hosts":["kecskemetsymphony.com"],"ticket_hosts":["kecskemetsymphony.com"],"artwork_hosts":["kecskemetsymphony.com"],"default_timezone":"Europe/Budapest","default_country_code":"HU","default_city":"Kecskemét","organizer_calendar":true,"adapter_note":"Official concert page explicitly links this same-host ICS; six future timed physical announcements passed live dry-run."},"syracuse-country-dancers-official":{"enabled":true,"fetch_enabled":true,"name":"Syracuse Country Dancers official dances","url":"https://syracusecountrydancers.org/events.ics","format":"ics","official":true,"auto_publish":true,"verified_at":"2026-12-14","allowed_hosts":["syracusecountrydancers.org"],"ticket_hosts":["syracusecountrydancers.org"],"artwork_hosts":["syracusecountrydancers.org"],"default_timezone":"America/New_York","default_country_code":"US","organizer_calendar":true,"adapter_note":"Official upcoming dances page links same-host ICS. Timed physical events only; date-only no-dance notices and missing locations are held. One malformed end-time announcement requires review."},"decay-olympia-official":{"enabled":true,"fetch_enabled":true,"name":"DECAY official Olympia arts calendar","url":"https://decay.events/events.ics","format":"ics","official":true,"auto_publish":true,"verified_at":"2026-12-14","allowed_hosts":["decay.events"],"ticket_hosts":["decay.events"],"artwork_hosts":["decay.events"],"default_timezone":"America/Los_Angeles","default_country_code":"US","default_city":"Olympia","default_venue_name":"DECAY","organizer_calendar":true,"include_categories":["Live Show","Live Performance","Dance Night","dance night/ live performance","Film","Visual Art","Drawing","Workshop","Dance party","masked required karaoke"],"excluded_event_ids":["b213c0f1-05cc-42d6-a7af-7739cf85f75a"],"adapter_note":"The venue events page explicitly links this official same-host iCalendar feed. Culture categories are reviewed and non-entertainment recurring entries remain excluded."}}}', true, 64, JSON_THROW_ON_ERROR);

$config['sources']['battlebots-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'name' => 'BattleBots official Las Vegas shows',
    'url' => 'https://battlebots.com/wp-json/tribe/events/v1/events?start_date=now',
    'format' => 'tribe-rest', 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-14', 'default_timezone' => 'America/Los_Angeles',
    'default_country_code' => 'US', 'country_names' => ['United States', 'USA'],
    'allowed_hosts' => ['battlebots.com'], 'ticket_hosts' => ['battlebots.com'],
    'artwork_hosts' => ['battlebots.com'],
    'adapter_note' => 'Official BattleBots site exposes The Events Calendar public REST feed; only future timed physical venue entries with matching local/UTC times and same-site event URLs are imported.',
];
$config['sources']['sunburn-india-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'name' => 'Sunburn Festival official India calendar',
    'url' => 'https://sunburn.in/wp-json/tribe/events/v1/events?start_date=now',
    'format' => 'tribe-rest', 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-14', 'default_timezone' => 'Asia/Kolkata',
    'default_country_code' => 'IN', 'country_names' => ['India'],
    'allowed_hosts' => ['sunburn.in'], 'ticket_hosts' => ['sunburn.in'],
    'artwork_hosts' => ['sunburn.in'],
    'adapter_note' => 'Official Sunburn public REST feed; only timed, fully addressed physical events with corroborated IST timestamps and same-site announcement URLs are published. Multi-city generic venue entries remain held.',
];
$config['sources']['kalk-bay-theatre-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'name' => 'Kalk Bay Theatre official shows',
    'url' => 'https://www.kalkbaytheatre.co.za/wp-json/tribe/events/v1/events?start_date=now',
    'format' => 'tribe-rest', 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-14', 'default_timezone' => 'Africa/Johannesburg',
    'default_country_code' => 'ZA', 'country_names' => ['South Africa'],
    'allowed_hosts' => ['www.kalkbaytheatre.co.za'], 'ticket_hosts' => ['www.kalkbaytheatre.co.za'],
    'artwork_hosts' => ['www.kalkbaytheatre.co.za'],
    'adapter_note' => 'Official event page links the same-site TEC calendar; only complete timed physical performances with corroborated UTC offset are published.',
];
$config['sources']['theatre-on-square-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'name' => 'Theatre on the Square official performances',
    'url' => 'https://theatreonthesquare.co.za/wp-json/tribe/events/v1/events?start_date=now',
    'format' => 'tribe-rest', 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-14', 'default_timezone' => 'Africa/Johannesburg',
    'default_country_code' => 'ZA', 'country_names' => ['South Africa'],
    'allowed_hosts' => ['theatreonthesquare.co.za'], 'ticket_hosts' => ['theatreonthesquare.co.za'],
    'artwork_hosts' => ['theatreonthesquare.co.za'],
    'exclude_patterns' => ['~\b(?:theatre closed|closed for festive)\b~iu'],
    'adapter_note' => 'Official shows page links the same-site TEC calendar; closure notices and incomplete announcements are held.',
];
$config['sources']['rusty-hook-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'name' => 'Rusty Hook official cultural events',
    'url' => 'https://www.rustyhook.co.za/wp-json/tribe/events/v1/events?start_date=now',
    'format' => 'tribe-rest', 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-14', 'default_timezone' => 'Africa/Johannesburg',
    'default_country_code' => 'ZA', 'country_names' => ['South Africa'],
    'allowed_hosts' => ['www.rustyhook.co.za'], 'ticket_hosts' => ['www.rustyhook.co.za'],
    'artwork_hosts' => ['www.rustyhook.co.za'],
    'adapter_note' => 'Official venue events page links the same-site TEC calendar. Complete physical workshops, markets and festivals are eligible; venue-less announcements remain held.',
];
$config['sources']['terra-libris-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'name' => 'Terra Libris official Salvador cultural calendar',
    'url' => 'https://eventos.terralibris.com.br/api/public/agenda.ics',
    'format' => 'ics', 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-14', 'default_timezone' => 'America/Bahia',
    'default_country_code' => 'BR', 'default_city' => 'Salvador',
    'allowed_hosts' => ['eventos.terralibris.com.br'],
    'ticket_hosts' => ['eventos.terralibris.com.br'],
    'artwork_hosts' => ['eventos.terralibris.com.br'],
    'organizer_calendar' => true,
    'adapter_note' => 'The official cultural venue publishes an open public agenda and links this live calendar. Five complete future physical announcements passed production dry-run; two missing complete date evidence remained held.',
];
$config['sources']['indonesia-coffee-festival-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'name' => 'Indonesia Coffee Festival official event',
    'url' => 'https://indocoffeefestival.com/',
    'format' => 'jsonld', 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-14', 'default_timezone' => 'Asia/Jakarta',
    'default_country_code' => 'ID', 'default_city' => 'Jakarta',
    'allowed_hosts' => ['indocoffeefestival.com'],
    'ticket_hosts' => ['indocoffeefestival.com'],
    'artwork_hosts' => ['cdn.pmone.id', 'indocoffeefestival.com'],
    'adapter_note' => 'Official site JSON-LD identifies the April 8-11 multi-day event, JIEXPO address and exact local hours. Its ICS uses an unexpanded RRULE, so the structured official homepage is refreshed instead. Do not duplicate co-located expo brands without distinct verified events.',
];
$config['sources']['ejns-portugal-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'name' => 'EJNS Portugal official cultural events',
    'url' => 'https://ejns.pt/wp-json/tribe/events/v1/events?start_date=now',
    'format' => 'tribe-rest', 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-14', 'default_timezone' => 'Europe/Lisbon',
    'default_country_code' => 'PT', 'country_names' => ['Portugal'],
    'allowed_hosts' => ['ejns.pt'], 'ticket_hosts' => ['ejns.pt'], 'artwork_hosts' => ['ejns.pt'],
    'adapter_note' => 'The official EJNS calendar and event page confirm the Lisbon cultural night, date, hours, venue and image. Portuguese /atividade/ canonical paths require strict same-host verification.',
];
$config['sources']['heartfelt-arena-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'name' => 'Heartfelt Arena official events',
    'url' => 'https://www.heartfeltarena.co.za/events', 'format' => 'heartfelt-public',
    'official' => true, 'auto_publish' => true, 'verified_at' => '2026-12-15',
    'default_timezone' => 'Africa/Johannesburg', 'default_country_code' => 'ZA',
    'default_city' => 'Pretoria', 'default_region' => 'Gauteng',
    'allowed_hosts' => ['www.heartfeltarena.co.za'],
    'ticket_hosts' => ['www.howler.co.za'],
    'artwork_hosts' => ['cdn.prod.website-files.com'],
    'adapter_note' => 'The official venue contact page corroborates its Pretoria address. Its All Events index links exact dated detail pages with an event-specific image and start/end times. The reviewed adapter excludes incomplete details.',
];
$config['sources']['venue-q117422472-eef6103f'] = [
    'enabled' => true, 'fetch_enabled' => true,
    'name' => 'Figurentheater Grashüpfer official programme',
    'url' => 'https://theater-treptower-park.de/wp-json/tribe/events/v1/events?start_date=now',
    'format' => 'tribe-rest', 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-15', 'default_timezone' => 'Europe/Berlin',
    'default_country_code' => 'DE', 'country_names' => ['Deutschland'],
    'event_id_from_url' => true,
    'allowed_hosts' => ['theater-treptower-park.de'],
    'ticket_hosts' => ['theater-treptower-park.de'],
    'artwork_hosts' => ['theater-treptower-park.de'],
    'verified_venue_identity' => [
        'names' => ['figurentheatergrashüpfer'], 'country_code' => 'DE',
        'country_names' => ['de', 'germany', 'deutschland'], 'city' => 'Berlin',
        'latitude' => 52.49166, 'longitude' => 13.46619,
    ],
    'adapter_note' => 'An already attested venue homepage links its same-host public event programme. Exact venue names, complete local and UTC times, Germany country and official event links remain required. The live dry probe accepted eight complete records and held two off-pattern URLs.',
];
$config['sources']['venue-q5035946-dc9b722e'] = [
    'enabled' => true, 'fetch_enabled' => true,
    'name' => 'Rome Capitol Theatre official programme',
    'url' => 'https://www.romecapitol.com/wp-json/tribe/events/v1/events?start_date=now',
    'format' => 'tribe-rest', 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-15', 'default_timezone' => 'America/New_York',
    'default_country_code' => 'US', 'country_names' => ['United States'],
    'event_id_from_url' => true,
    'allowed_hosts' => ['www.romecapitol.com'],
    'ticket_hosts' => ['www.romecapitol.com'],
    'artwork_hosts' => ['www.romecapitol.com'],
    'verified_venue_identity' => [
        'names' => ['capitoltheatre', 'romecapitoltheatre'], 'country_code' => 'US',
        'country_names' => ['us', 'unitedstates', 'usa', 'unitedstatesofamerica'],
        'city' => 'Rome', 'latitude' => 43.2121, 'longitude' => -75.4601,
    ],
    'adapter_note' => 'An already attested theatre homepage links its same-host public event programme. The live dry probe accepted four timed theatre announcements and held records with no venue or incomplete timing.',
];
$config['sources']['venue-q990769-01e7d43e'] = [
    'enabled' => true, 'fetch_enabled' => true,
    'name' => 'Brotfabrik Berlin official cultural programme',
    'url' => 'https://brotfabrik-berlin.de/wp-json/tribe/events/v1/events?start_date=now',
    'format' => 'tribe-rest', 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-15', 'default_timezone' => 'Europe/Berlin',
    'default_country_code' => 'DE', 'country_names' => ['Germany', 'Deutschland'],
    'event_id_from_url' => true,
    'allowed_hosts' => ['brotfabrik-berlin.de'],
    'ticket_hosts' => ['brotfabrik-berlin.de'],
    'artwork_hosts' => ['brotfabrik-berlin.de'],
    'verified_venue_identity' => [
        'names' => ['brotfabrik', 'kinobrotfabrik', 'galeriebrotfabrik',
            'atelierbrotfabrik', 'bühnebrotfabrik'],
        'country_code' => 'DE', 'country_names' => ['de', 'germany', 'deutschland'],
        'city' => 'Berlin', 'latitude' => 52.5527, 'longitude' => 13.4303,
    ],
    'adapter_note' => 'The already attested Brotfabrik venue and its own site identify the cinema, gallery, studio and stage at Caligariplatz 1. The same-host calendar uses /veranstaltung/ pages. The bounded live probe accepted 18/30 sampled records, including eight existing IDs; countryless, incomplete or unsafe-image entries remain held.',
];

$config['sources']['egotickets-accra']['reviewed_ticket_hosts'] = ['www.xecutepass.com'];
$config['sources']['egotickets-accra']['reviewed_ticket_urls'] = [
    // The organizer's current site explicitly links this booking page and
    // identifies Xecute Pass as its official ticket partner.
    'egotickets.com-71479' => 'https://www.xecutepass.com/e/nimolive-2',
];
$config['sources']['duke-saloon-rest-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'name' => 'The Duke Saloon official Victoria calendar',
    'url' => 'https://thedukesaloon.com/wp-json/tribe/events/v1/events?start_date=now&per_page=50',
    'format' => 'tribe-rest', 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-14', 'default_timezone' => 'America/Vancouver',
    // B.C. moved to UTC-7 year round in 2026. The host's PHP tzdb is older
    // than that change; this reviewed offset keeps import and display correct.
    'verified_fixed_offset' => '-07:00', 'announced_offsets' => true,
    'default_country_code' => 'CA', 'country_names' => ['Canada'],
    'allowed_hosts' => ['thedukesaloon.com'], 'ticket_hosts' => ['thedukesaloon.com'],
    'artwork_hosts' => ['thedukesaloon.com'],
    'adapter_note' => 'The venue calendar links the same-site public REST feed. Timed physical events must have matching local and UTC timestamps under B.C. permanent Pacific time (UTC-7 since March 2026).',
];
$config['sources']['porgy-bess-vienna-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'name' => 'Porgy & Bess Vienna official programme',
    'url' => 'https://www.porgy.at/en/events/upcoming', 'format' => 'porgy-public',
    'official' => true, 'auto_publish' => true, 'verified_at' => '2026-12-15',
    'default_timezone' => 'Europe/Vienna', 'default_country_code' => 'AT',
    'default_city' => 'Vienna', 'default_venue_name' => 'Jazz- & Music-Club Porgy & Bess',
    'allowed_hosts' => ['www.porgy.at'], 'ticket_hosts' => ['www.porgy.at'],
    'artwork_hosts' => ['www.porgy.at'],
    'verified_venue_identity' => [
        'names' => ['jazzmusicclubporgybess'], 'country_code' => 'AT',
        'country_names' => ['at', 'austria'], 'city' => 'Vienna',
        'latitude' => 48.206829, 'longitude' => 16.376698,
    ],
    'adapter_note' => 'The official site links its dated programme and per-event iCalendar exports. The visible Riemergasse 11, 1010 Wien contact address was independently matched to the venue coordinate. Every published event requires a matching official detail page, UID, title, start time, physical address and specific image; batches are bounded to six.',
];
$config['sources']['theater-phoenix-linz-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'name' => 'Theater Phönix Linz official programme',
    'url' => 'https://www.theater-phoenix.at/termine', 'format' => 'phoenix-public',
    'official' => true, 'auto_publish' => true, 'verified_at' => '2026-12-16',
    'default_timezone' => 'Europe/Vienna', 'default_country_code' => 'AT',
    'default_city' => 'Linz', 'default_venue_name' => 'Theater Phönix',
    'allowed_hosts' => ['www.theater-phoenix.at'], 'ticket_hosts' => ['www.theater-phoenix.at'],
    'artwork_hosts' => ['www.theater-phoenix.at'],
    'verified_venue_identity' => [
        'names' => ['theaterphönix'], 'country_code' => 'AT',
        'country_names' => ['at', 'austria', 'österreich'], 'city' => 'Linz',
        'latitude' => 48.2912, 'longitude' => 14.2971,
    ],
    'adapter_note' => 'The official contact page states Wiener Straße 25, 4020 Linz. The repeatable official schedule publishes each performance date, start time, room, title and a matching detail block with specific artwork. The adapter cross-checks those fields and marks end times as unannounced rather than inventing them.',
];
$config['sources']['horseshoe-toronto'] = [
    ...$config['sources']['horseshoe-toronto'],
    'fetch_enabled' => true, 'format' => 'horseshoe-public',
    'adapter_note' => 'The official upcoming-shows page has distinct Event JSON-LD cards cross-checked against visible title/date and same-card artwork. Only the official venue detail and Tixr booking link are accepted. The published door time is not treated as a show start time.',
];
// Polo Beach Club's official events page also publishes a bounded REST
// calendar. Preserve canonical event URLs as IDs so the existing Accra
// listings update in place rather than duplicating on the next refresh.
$config['sources']['thepolobeachclub-com'] = [
    ...$config['sources']['thepolobeachclub-com'],
    'url' => 'https://www.thepolobeachclub.com/wp-json/tribe/events/v1/events?start_date=now&per_page=50',
    'format' => 'tribe-rest', 'country_names' => ['Ghana'],
    'event_id_from_url' => true,
    'adapter_note' => 'The official venue calendar exposes a same-host public REST feed. Live checks found 18 future timed physical Accra announcements, with canonical URLs matching the already imported source records. Non-specific logo images are withheld.',
];
$config['sources']['teatr-polski-bielsko-official'] = [
    'enabled' => true, 'fetch_enabled' => true,
    'name' => 'Teatr Polski Bielsko-Biała official repertoire',
    'url' => 'https://teatr.bielsko.pl/api/repertoire', 'format' => 'teapp-public',
    'official' => true, 'auto_publish' => true, 'verified_at' => '2026-12-16',
    'default_timezone' => 'Europe/Warsaw', 'default_country_code' => 'PL',
    'default_city' => 'Bielsko-Biała', 'default_venue_name' => 'Teatr Polski',
    'default_venue_address' => 'ul. 1 Maja 1, 43-300 Bielsko-Biała',
    'allowed_hosts' => ['teatr.bielsko.pl'], 'ticket_hosts' => ['teatr.bielsko.pl'],
    'artwork_hosts' => ['api.teatrbielsko.teapp.pl'],
    'verified_venue_identity' => [
        'names' => ['teatrpolskiinbielskobiała', 'polishtheatre', 'teatrpolskibielskobiała',
            'teatrpolskiwbielskubiałej', 'państwowyteatrpolskiwbielskubiałej'],
        'name' => 'Teatr Polski in Bielsko-Biała', 'country_code' => 'PL',
        'country_names' => ['pl', 'poland'], 'city' => 'Bielsko-Biała',
        'latitude' => 49.8211, 'longitude' => 19.0453,
    ],
    'adapter_note' => 'The official venue homepage lists 1 Maja 1, 43-300 Bielsko-Biała, independently matched to its venue coordinates. Its same-host public repertoire contains timed performances and official /spektakl/ details with distinct, verified raster artwork. Off-venue, hidden, incomplete and unillustrated records remain held.',
];
$config['sources']['grianan-letterkenny-official'] = [
    'enabled' => true, 'fetch_enabled' => true,
    'name' => 'An Grianán Theatre official event guide',
    'url' => 'https://angrianan.com/events/', 'format' => 'grianan-public',
    'official' => true, 'auto_publish' => true, 'verified_at' => '2026-12-16',
    'default_timezone' => 'Europe/Dublin', 'default_country_code' => 'IE',
    'default_city' => 'Letterkenny', 'default_venue_name' => 'An Grianán Theatre',
    'default_venue_address' => 'Port Rd, Letterkenny, Co. Donegal F92 RV1F, Ireland',
    'allowed_hosts' => ['angrianan.com'], 'ticket_hosts' => ['angrianan.com'],
    'artwork_hosts' => ['angrianan.com'], 'country_names' => ['Ireland'],
    'verified_venue_identity' => [
        'names' => ['angrianántheatre', 'angrianantheatre'],
        'name' => 'An Grianán Theatre', 'country_code' => 'IE',
        'country_names' => ['ie', 'ireland'], 'city' => 'Letterkenny',
        'latitude' => 54.95305556, 'longitude' => -7.73138889,
    ],
    'adapter_note' => 'The official venue site identifies its Port Rd theatre and links a repeatable show guide. The reviewed adapter requires matching same-site detail titles, explicit year and local performance times, the exact theatre identity and individual official artwork; incomplete records remain held.',
];
$config['sources']['vendelbohus-hjorring-official'] = [
    'enabled' => true, 'fetch_enabled' => true,
    'name' => 'Vendelbohus official Hjørring programme',
    'url' => 'https://vendelbohus.dk/det-sker/', 'format' => 'vendelbohus-public',
    'official' => true, 'auto_publish' => true, 'verified_at' => '2026-12-16',
    'default_timezone' => 'Europe/Copenhagen', 'default_country_code' => 'DK',
    'default_city' => 'Hjørring', 'default_venue_name' => 'Vendelbohus',
    'default_venue_address' => 'Nørregade 22, 9800 Hjørring, Denmark',
    'allowed_hosts' => ['vendelbohus.dk'], 'ticket_hosts' => ['vendelbohus.dk'],
    'artwork_hosts' => ['vendelbohus.dk'], 'country_names' => ['Denmark'],
    'verified_venue_identity' => [
        'names' => ['vendelbohus'], 'name' => 'Vendelbohus',
        'country_code' => 'DK', 'country_names' => ['dk', 'denmark'],
        'city' => 'Hjørring', 'latitude' => 57.462423, 'longitude' => 9.983751,
    ],
    'adapter_note' => 'Official venue contact identifies Nørregade 22. The venue programme identifies every listed show as in-house, including external organizers. The pinned adapter requires a same-site detail title, date, local start time and specific artwork to agree with its page-embedded index; lectures and unclassified items remain held.',
];
$config['sources']['ottawa-little-theatre-official'] = [
    'enabled' => true, 'fetch_enabled' => true,
    'name' => 'Ottawa Little Theatre official 2027 season',
    'url' => 'https://www.ottawalittletheatre.com/2027-season/', 'format' => 'ottawa-little-theatre-public',
    'official' => true, 'auto_publish' => true, 'verified_at' => '2026-12-16',
    'default_timezone' => 'America/Toronto', 'default_country_code' => 'CA',
    'default_city' => 'Ottawa', 'default_venue_name' => 'Ottawa Little Theatre',
    'default_venue_address' => '400 King Edward Avenue, Ottawa, Ontario K1N 7M7, Canada',
    'allowed_hosts' => ['www.ottawalittletheatre.com'], 'ticket_hosts' => ['www.ottawalittletheatre.com'],
    'artwork_hosts' => ['www.ottawalittletheatre.com'], 'country_names' => ['Canada'],
    'verified_venue_identity' => [
        'names' => ['ottawalittletheatre'], 'name' => 'Ottawa Little Theatre',
        'country_code' => 'CA', 'country_names' => ['ca', 'canada'],
        'city' => 'Ottawa', 'latitude' => 45.428211, 'longitude' => -75.685807,
    ],
    'adapter_note' => 'The official 2027 season links distinct in-house productions and the official contact page identifies the King Edward Avenue theatre. The pinned reader requires matching same-site title, an explicit bounded performance range, the stated Wednesday-to-Sunday times and specific official art. Unclear shows stay held.',
];
$config['sources']['three-arena-dublin-official'] = [
    'enabled' => true, 'fetch_enabled' => true,
    'name' => '3Arena Dublin official show calendar',
    'url' => 'https://3arena.ie/events', 'format' => 'three-arena-public',
    'official' => true, 'auto_publish' => true, 'verified_at' => '2026-12-16',
    'default_timezone' => 'Europe/Dublin', 'default_country_code' => 'IE',
    'default_city' => 'Dublin', 'default_venue_name' => '3Arena',
    'default_venue_address' => '3Arena, North Wall Quay, Dublin 1, D01 EW90, Ireland',
    'allowed_hosts' => ['3arena.ie'], 'ticket_hosts' => ['3arena.ie'],
    'artwork_hosts' => ['3arena.ie'], 'country_names' => ['Ireland'],
    'verified_venue_identity' => [
        'names' => ['3arena'], 'name' => '3Arena',
        'country_code' => 'IE', 'country_names' => ['ie', 'ireland'],
        'city' => 'Dublin', 'latitude' => 53.3474, 'longitude' => -6.2285,
    ],
    'adapter_note' => 'Official contact page identifies North Wall Quay, Dublin. The pinned reader requires a same-site show list, matching detail title, explicit dated door-time panel and show-specific artwork. Door opening is not claimed as performance start; show time remains to be confirmed. Sold-out dates are held.',
];
$config['sources']['national-concert-hall-dublin-official'] = [
    'enabled' => true, 'fetch_enabled' => true,
    'name' => 'National Concert Hall Dublin official concerts',
    'url' => 'https://www.nch.ie/all-events-listing/', 'format' => 'national-concert-hall-public',
    'official' => true, 'auto_publish' => true, 'verified_at' => '2026-12-16',
    'default_timezone' => 'Europe/Dublin', 'default_country_code' => 'IE',
    'default_city' => 'Dublin', 'default_venue_name' => 'National Concert Hall',
    'default_venue_address' => 'Earlsfort Terrace, Dublin 2, D02 N527, Ireland',
    'allowed_hosts' => ['www.nch.ie'], 'ticket_hosts' => ['www.nch.ie'],
    'artwork_hosts' => ['tickets.nch.ie'],
    'artwork_host_path_prefixes' => ['tickets.nch.ie' => '/content/Images/NCH-2018/'],
    'country_names' => ['Ireland'],
    'verified_venue_identity' => [
        'names' => ['nationalconcerthall'], 'name' => 'National Concert Hall',
        'country_code' => 'IE', 'country_names' => ['ie', 'ireland'],
        'city' => 'Dublin', 'latitude' => 53.33464, 'longitude' => -6.25909,
    ],
    'adapter_note' => 'Official address identifies Earlsfort Terrace. Only single-dated Main Stage concerts with matching index/detail title, date and time, and publisher-ticket-hosted specific art are imported. Multi-performance ranges and offsite or unreviewed rooms stay held.',
];
$config['sources']['music-hall-portsmouth-official'] = [
    'enabled' => true, 'fetch_enabled' => true,
    'name' => 'The Music Hall Portsmouth official calendar',
    'url' => 'https://www.themusichall.org/calendar/', 'format' => 'music-hall-portsmouth-public',
    'official' => true, 'auto_publish' => true, 'verified_at' => '2026-12-16',
    'default_timezone' => 'America/New_York', 'default_country_code' => 'US',
    'default_city' => 'Portsmouth', 'default_venue_name' => 'The Music Hall',
    'allowed_hosts' => ['www.themusichall.org'], 'ticket_hosts' => ['www.themusichall.org'],
    'artwork_hosts' => ['www.themusichall.org'],
    'artwork_host_path_prefixes' => ['www.themusichall.org' => '/wp-content/uploads/'],
    'country_names' => ['United States', 'USA'],
    'verified_venue_identity' => [
        'names' => ['themusichall', 'themusichallhistorictheater', 'themusichalllounge'],
        'name' => 'The Music Hall', 'country_code' => 'US',
        'country_names' => ['us', 'usa', 'unitedstates', 'unitedstatesofamerica'],
        'city' => 'Portsmouth', 'latitude' => 43.0758, 'longitude' => -70.7600,
    ],
    'adapter_note' => 'The official calendar and EntertainmentBusiness data identify 28 Chestnut Street and its 131 Congress Street Lounge. The pinned reader accepts only same-site indexed detail pages whose title, exact future date, room and publisher artwork agree; offsite and ambiguous shows remain held.',
];
$config['sources']['petit-theatre-vieux-noranda-official'] = [
    'enabled' => true, 'fetch_enabled' => true,
    'name' => 'Le Petit Théâtre du Vieux Noranda official calendar',
    'url' => 'https://petittheatre.org/wp-json/tribe/events/v1/events?start_date=now&per_page=50',
    'format' => 'tribe-rest', 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-16', 'default_timezone' => 'America/Toronto',
    'timezone' => 'America/Toronto', 'default_country_code' => 'CA',
    'country_code' => 'CA', 'country_names' => ['Canada'],
    'default_city' => 'Rouyn-Noranda', 'default_venue_name' => 'Le Petit Théâtre du Vieux Noranda',
    'allowed_hosts' => ['petittheatre.org'], 'ticket_hosts' => ['petittheatre.org'],
    'artwork_hosts' => ['petittheatre.org'],
    'artwork_host_path_prefixes' => ['petittheatre.org' => '/wp-content/uploads/'],
    'verified_venue_street' => '112 7e rue', 'verified_venue_city' => 'Rouyn-Noranda',
    'verified_venue_identity' => [
        'names' => ['petitthéatreduvieuxnoranda'],
        'name' => 'Le Petit Théâtre du Vieux Noranda', 'country_code' => 'CA',
        'country_names' => ['ca', 'canada'], 'city' => 'Rouyn-Noranda',
        'latitude' => 48.2473306, 'longitude' => -79.0160306,
    ],
    'adapter_note' => 'The official contact page confirms 112 7e rue, Rouyn-Noranda. The same-host public calendar has 21 upcoming entries. Only timed physical announcements at that exact street and city with matching local/UTC timestamps are accepted; inconsistent publisher UTC offsets remain held.',
];
$config['sources']['somerville-theatre-official'] = [
    'enabled' => true, 'fetch_enabled' => true,
    'name' => 'Somerville Theatre official repertoire calendar',
    'url' => 'https://www.somervilletheatre.com/calendar/',
    'format' => 'somerville-theatre-public', 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-16', 'default_timezone' => 'America/New_York',
    'default_country_code' => 'US', 'default_city' => 'Somerville',
    'default_venue_name' => 'Somerville Theatre',
    'allowed_hosts' => ['www.somervilletheatre.com'],
    'ticket_hosts' => ['www.somervilletheatre.com'],
    'artwork_hosts' => ['www.somervilletheatre.com'],
    'artwork_host_path_prefixes' => ['www.somervilletheatre.com' => '/wp-content/uploads/'],
    'verified_venue_identity' => [
        'names' => ['somervilletheatre'], 'name' => 'Somerville Theatre',
        'country_code' => 'US', 'country_names' => ['us', 'unitedstates', 'usa'],
        'city' => 'Somerville', 'latitude' => 42.39676286, 'longitude' => -71.12287903,
    ],
    'adapter_note' => 'Official contact page identifies 55 Davis Square. Exact same-site repertoire cards provide show detail, date, local time and specific official poster. Offsite rooms, unknown dates, missing art, past shows and ambiguous DST wall times remain held.',
];
$config['sources']['mayo-arts-official'] = [
    'enabled' => true, 'fetch_enabled' => true,
    'name' => 'Mayo Performing Arts Center official calendar',
    'url' => 'https://www.mayoarts.org/events/', 'format' => 'mayo-arts-public',
    'official' => true, 'auto_publish' => true, 'verified_at' => '2027-01-01',
    'default_timezone' => 'America/New_York', 'default_country_code' => 'US',
    'default_city' => 'Morristown', 'default_region' => 'New Jersey',
    'default_venue_name' => 'Mayo Performing Arts Center',
    'allowed_hosts' => ['www.mayoarts.org'], 'ticket_hosts' => ['secure.mayoarts.org'],
    'artwork_hosts' => ['www.mayoarts.org'],
    'artwork_host_path_prefixes' => ['www.mayoarts.org' => '/wp-content/uploads/'],
    'verified_venue_identity' => [
        'names' => ['mayoperformingartscenter'], 'name' => 'Mayo Performing Arts Center',
        'country_code' => 'US', 'country_names' => ['us', 'usa', 'unitedstates', 'unitedstatesofamerica'],
        'city' => 'Morristown', 'latitude' => 40.7941, 'longitude' => -74.4781,
    ],
    'adapter_note' => 'Wikidata venue coordinates independently match the official PerformingArtsTheater identity at 100 South Street. Only one-date, one-time official show cards with a same-site detail and specific publisher art are accepted; uncertain ranges, changed identity and offsite links remain held.',
];
$config['sources']['bamberg-marionette-official'] = [
    'enabled' => true, 'fetch_enabled' => true,
    'name' => 'Bamberger Marionettentheater official programme',
    'url' => 'https://www.bamberger-marionettentheater.de/spielplan-uebersicht/monatsspielplan',
    'format' => 'bamberg-marionette-public', 'official' => true, 'auto_publish' => true,
    'verified_at' => '2027-01-01', 'default_timezone' => 'Europe/Berlin',
    'default_country_code' => 'DE', 'default_city' => 'Bamberg',
    'default_region' => 'Bavaria', 'default_venue_name' => 'Bamberger Marionettentheater',
    'allowed_hosts' => ['www.bamberger-marionettentheater.de'],
    'artwork_hosts' => ['www.bamberger-marionettentheater.de'],
    'artwork_host_path_prefixes' => ['www.bamberger-marionettentheater.de' => '/images/jem/events/'],
    'verified_venue_identity' => [
        'names' => ['bambergermarionettentheater'],
        'name' => 'Bamberger Marionettentheater', 'country_code' => 'DE',
        'country_names' => ['de', 'germany', 'deutschland'],
        'city' => 'Bamberg', 'latitude' => 49.894111, 'longitude' => 10.881111,
    ],
    'adapter_note' => 'Official calendar and contact page attest Untere Sandstraße 30; Wikidata Q805950 supplies independent coordinates. Only venue-bound single-time Joomla cards with official detail and specific art are accepted. Ignore the page’s misleading UTC offset and corroborate its local German date/time; incomplete cards remain held.',
];
$config['sources']['finlandia-hall-official'] = [
    'enabled' => true, 'fetch_enabled' => true,
    'name' => 'Finlandia Hall official upcoming events',
    'url' => 'https://www.finlandiatalo.fi/en/planning-an-event/upcoming-events/',
    'format' => 'finlandia-hall-public', 'official' => true, 'auto_publish' => true,
    'verified_at' => '2027-01-01', 'default_timezone' => 'Europe/Helsinki',
    'default_country_code' => 'FI', 'default_city' => 'Helsinki',
    'default_region' => 'Uusimaa', 'default_venue_name' => 'Finlandia Hall',
    'allowed_hosts' => ['www.finlandiatalo.fi'],
    'artwork_hosts' => ['www.finlandiatalo.fi'],
    'artwork_host_path_prefixes' => ['www.finlandiatalo.fi' => '/wp-content/uploads/'],
    'verified_venue_identity' => [
        'names' => ['finlandiahall'], 'name' => 'Finlandia Hall',
        'country_code' => 'FI', 'country_names' => ['fi', 'finland', 'suomi'],
        'city' => 'Helsinki', 'latitude' => 60.17606, 'longitude' => 24.93346,
    ],
    'adapter_note' => 'Official contact lists Mannerheimintie 13e and independent Alvar Aalto map confirms the building coordinates. Only same-host event details linked by the current official index, with exact Hall location, date, local wall time and specific art are accepted. The publisher labels local wall time +00:00; compare it with visible time and convert using Europe/Helsinki. Other rooms, uncertain times and changed pages remain held.',
];
$config['sources']['bridgeworks-official'] = [
    'enabled' => true, 'fetch_enabled' => true,
    'name' => 'Bridgeworks official Hamilton events calendar',
    'url' => 'https://bridgeworks.ca/',
    'format' => 'bridgeworks-public', 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-16', 'default_timezone' => 'America/Toronto',
    'default_country_code' => 'CA', 'default_city' => 'Hamilton',
    'default_venue_name' => 'Bridgeworks',
    'allowed_hosts' => ['bridgeworks.ca'],
    'ticket_hosts' => ['tixr.com', 'www.tixr.com', 'events.humanitix.com', 'feverup.com', 'admitone.com', 'www.admitone.com'],
    'artwork_hosts' => ['images.squarespace-cdn.com'],
    'artwork_host_path_prefixes' => ['images.squarespace-cdn.com' => '/content/v1/5fbd51ab8216760f3dffbabe/'],
    'verified_venue_identity' => [
        'names' => ['bridgeworks'], 'name' => 'Bridgeworks',
        'country_code' => 'CA', 'country_names' => ['ca', 'canada'],
        'city' => 'Hamilton', 'latitude' => 43.2647924, 'longitude' => -79.8725521,
    ],
    'adapter_note' => 'Bridgeworks official Hamilton site lists dated upcoming shows at 200 Caroline St. N. Only cards with a stated show start or explicit operating hours, venue-owned specific artwork and vetted ticket hosts are imported. Door-only, ambiguous, past or incomplete cards remain held.',
];
$config['sources']['helsinki-city-theatre-main-stage'] = [
    'enabled' => true, 'fetch_enabled' => true,
    'name' => 'Helsinki City Theatre official main-stage programme',
    'url' => 'https://hkt.fi/esitykset/',
    'format' => 'helsinki-city-theatre-public', 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-16', 'default_timezone' => 'Europe/Helsinki',
    'default_country_code' => 'FI', 'default_city' => 'Helsinki',
    'default_venue_name' => 'Helsinki City Theatre',
    'allowed_hosts' => ['hkt.fi'], 'ticket_hosts' => ['www.lippu.fi'],
    'artwork_hosts' => ['hkt.fi'],
    'artwork_host_path_prefixes' => ['hkt.fi' => '/wp-content/uploads/'],
    'verified_venue_identity' => [
        'names' => ['helsinkicitytheatre'], 'name' => 'Helsinki City Theatre',
        'country_code' => 'FI', 'country_names' => ['fi', 'finland', 'suomi'],
        'city' => 'Helsinki', 'latitude' => 60.18194444444444, 'longitude' => 24.9425,
    ],
    'adapter_note' => 'Official HKT main-stage programme and public ticket-list API corroborate show title, exact local performance date/time and Suuri näyttämö. The publisher confirms Eläintarhantie 5, 00530 Helsinki. Other stages, unavailable tickets, unclear time or art remain held.',
];
$config['sources']['oslo-konserthus-official'] = [
    'enabled' => true, 'fetch_enabled' => true,
    'name' => 'Oslo Konserthus official programme',
    'url' => 'https://oslokonserthus.no/api/program',
    'format' => 'oslo-concert-hall-public', 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-16', 'default_timezone' => 'Europe/Oslo',
    'default_country_code' => 'NO', 'default_city' => 'Oslo',
    'default_venue_name' => 'Oslo Konserthus',
    'allowed_hosts' => ['oslokonserthus.no'], 'ticket_hosts' => ['billetter.okh.no'],
    'artwork_hosts' => ['cdn.mustasj.dev'],
    'artwork_host_path_prefixes' => ['cdn.mustasj.dev' => '/okh/production/bilder/'],
    'verified_venue_identity' => [
        'names' => ['oslokonserthus'], 'name' => 'Oslo Konserthus',
        'country_code' => 'NO', 'country_names' => ['no', 'norway', 'norge'],
        'city' => 'Oslo', 'latitude' => 59.91306, 'longitude' => 10.72972,
    ],
    'adapter_note' => 'The official Oslo Konserthus contact page confirms Munkedamsveien 14. Its public first-party programme API supplies exact dated performances, hall, show page, ticket link and specific images. Only the two rooms in this building, valid Oslo-local times and available official tickets are imported; Røverstaden, sold-out and cancelled performances are held.',
];
$config['sources']['grieghallen-bergen-official'] = [
    'enabled' => true, 'fetch_enabled' => true,
    'name' => 'Grieghallen Bergen official event calendar',
    'url' => 'https://www.grieghallen.no/en/events/',
    'format' => 'grieghallen-public', 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-16', 'default_timezone' => 'Europe/Oslo',
    'default_country_code' => 'NO', 'default_city' => 'Bergen',
    'default_venue_name' => 'Grieghallen',
    'allowed_hosts' => ['www.grieghallen.no'],
    'ticket_hosts' => ['www.ticketmaster.no', 'billett.fib.no', 'billetter.harmonien.no', 'tix.no'],
    'artwork_hosts' => ['st-3e7unmpj5a.nf.cdn.netflexapp.com'],
    'artwork_host_path_prefixes' => ['st-3e7unmpj5a.nf.cdn.netflexapp.com' => '/media/rc/1200x630/'],
    'verified_venue_identity' => [
        'names' => ['grieghallen'], 'name' => 'Grieghallen',
        'country_code' => 'NO', 'country_names' => ['no', 'norway', 'norge'],
        'city' => 'Bergen', 'latitude' => 60.388768, 'longitude' => 5.319596,
    ],
    'adapter_note' => 'The official contact page identifies Edvard Griegs Plass 1, 5015 Bergen; the venue event page publishes a dated JSON calendar, same-site detail paths and specific poster paths. The pinned reader requires exact UTC/local time corroboration, vetted image host and stable performance IDs. Offsite URLs, invalid dates, unspecific images, all-day and sold-out entries remain held.',
];
$config['sources']['st-giles-edinburgh-official'] = [
    'enabled' => true, 'fetch_enabled' => true,
    'name' => 'St Giles Cathedral Edinburgh official concerts',
    'url' => 'https://www.stgilescathedral.org.uk/events/',
    'format' => 'st-giles-public', 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-16', 'default_timezone' => 'Europe/London',
    'default_country_code' => 'GB', 'default_city' => 'Edinburgh',
    'default_venue_name' => 'St Giles Cathedral',
    'allowed_hosts' => ['www.stgilescathedral.org.uk'], 'ticket_hosts' => [],
    'artwork_hosts' => ['images.squarespace-cdn.com'],
    'artwork_host_path_prefixes' => ['images.squarespace-cdn.com' => '/content/v1/627bb98b7503e23c3b14b190/'],
    'verified_venue_identity' => [
        'names' => ['stgilescathedral', 'stgilescathedraledinburgh'],
        'name' => 'St Giles Cathedral', 'country_code' => 'GB',
        'country_names' => ['gb', 'uk', 'united kingdom'], 'city' => 'Edinburgh',
        'latitude' => 55.949609, 'longitude' => -3.1909776,
    ],
    'adapter_note' => 'The official events page names the cathedral and postcode; its contact page gives High Street, Edinburgh EH1 1RE. Only dated upcoming entertainment concerts with local time, same-site detail and specific Squarespace artwork are imported; worship, services, decorating and incomplete cards are excluded.',
];
$config['sources']['old-bar-melbourne-official-json'] = [
    'enabled' => true, 'fetch_enabled' => true,
    'name' => 'The Old Bar Melbourne official gig calendar',
    'url' => 'https://www.theoldbar.com.au/gigs?format=json',
    'format' => 'squarespace-venue-json', 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-16', 'default_timezone' => 'Australia/Melbourne',
    'default_country_code' => 'AU', 'default_city' => 'Melbourne',
    'default_venue_name' => 'The Old Bar',
    'allowed_hosts' => ['www.theoldbar.com.au'], 'ticket_hosts' => [],
    'artwork_hosts' => ['images.squarespace-cdn.com'],
    'artwork_host_path_prefixes' => ['images.squarespace-cdn.com' => '/content/v1/60d7d51492e1dd1aae756ce0/'],
    'verified_venue_identity' => [
        'names' => ['theoldbar'], 'name' => 'The Old Bar',
        'country_code' => 'AU', 'country_names' => ['au', 'australia'],
        'city' => 'Melbourne', 'timezone' => 'Australia/Melbourne',
        'latitude' => -37.798362, 'longitude' => 144.977083,
        'venue_address' => '74-76 Johnston Street, Fitzroy VIC 3065, Australia',
        'address_line1' => '74-76 Johnston Street',
        'address_line2_contains' => ['Fitzroy', '3065'], 'address_country' => 'Australia',
        'calendar_path' => 'gigs',
        'squarespace_site_id' => '60d7d51492e1dd1aae756ce0',
        'squarespace_collection_id' => '60d7d61c6c3ab579ee689ca6',
    ],
    'adapter_note' => 'The venue homepage confirms 74-76 Johnston Street, Fitzroy, and an independent Melbourne tourism listing confirms its live-music venue status. The first-party Squarespace JSON feed carries future gigs; every imported row must match the exact venue name, street, postcode, country and coordinates, plus stable ID, date and venue-owned specific artwork. Offsite/default-location and incomplete rows are held.',
];
$config['sources']['universal-sydney-official-json'] = [
    'enabled' => true, 'fetch_enabled' => true,
    'name' => 'Universal Sydney official event calendar',
    'url' => \App\Services\EventSources\UniversalSydneyCalendar::URL,
    'format' => 'universal-sydney-public', 'official' => true, 'auto_publish' => true,
    'verified_at' => '2027-01-02', 'default_timezone' => 'Australia/Sydney',
    'default_country_code' => 'AU', 'default_city' => 'Sydney',
    'default_venue_name' => 'Universal Sydney',
    'allowed_hosts' => ['www.universal.sydney'], 'ticket_hosts' => ['www.universal.sydney'],
    'artwork_hosts' => ['lttqljiwvihatwenlcrh.supabase.co'],
    'artwork_host_path_prefixes' => ['lttqljiwvihatwenlcrh.supabase.co' => '/storage/v1/object/public/universal-media/'],
    'verified_venue_identity' => [
        'names' => ['universalsydney'], 'name' => 'Universal Sydney',
        'country_code' => 'AU', 'country_names' => ['au', 'australia'],
        'city' => 'Sydney', 'timezone' => 'Australia/Sydney',
        'latitude' => -33.8790061, 'longitude' => 151.2144469,
        'venue_address' => '85–95 Oxford Street, Darlinghurst NSW 2010, Australia',
    ],
    'adapter_note' => 'The venue-owned public bootstrap replaced a retired Squarespace feed. It names the active 85–95 Oxford Street venue and contains approved, published date-specific shows. Only future dated rows with exact clocks and venue-owned event artwork survive; links lead to the matching official event page because some vendor ticket links are reused across dates.',
];
$config['sources']['grand-croton-official-json'] = [
    'enabled' => true, 'fetch_enabled' => true,
    'name' => 'The Grand Croton official event calendar',
    'url' => 'https://thegrandcroton.com/happening?format=json',
    'format' => 'squarespace-venue-json', 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-16', 'default_timezone' => 'America/New_York',
    'default_country_code' => 'US', 'default_city' => 'Croton-on-Hudson',
    'default_venue_name' => 'The Grand',
    'allowed_hosts' => ['thegrandcroton.com'], 'ticket_hosts' => [],
    'artwork_hosts' => ['images.squarespace-cdn.com'],
    'artwork_host_path_prefixes' => ['images.squarespace-cdn.com' => '/content/v1/6769c8a1bda18a67a892982b/'],
    'verified_venue_identity' => [
        'names' => ['thegrand', 'thegrandcroton'], 'name' => 'The Grand',
        'country_code' => 'US', 'country_names' => ['us', 'usa', 'united states'],
        'city' => 'Croton-on-Hudson', 'timezone' => 'America/New_York',
        'latitude' => 41.2090907, 'longitude' => -73.8837364,
        'venue_address' => '130 Grand Street, Croton-on-Hudson, NY 10520, United States',
        'address_line1' => '130 Grand Street', 'address_line2_contains' => ['Croton-on-Hudson', '10520'],
        'address_country' => 'United States', 'calendar_path' => 'happening',
        'squarespace_site_id' => '6769c8a1bda18a67a892982b',
        'squarespace_collection_id' => '686585653b759054410355d8',
        'venue_only_calendar' => true,
    ],
    'adapter_note' => 'The official venue calendar, official Getting Here page, local government license record and independent live-music venue listings corroborate The Grand at 130 Grand Street. This Squarespace publisher uses empty event address fields with its default NYC map marker. The venue-only exception is pinned to that exact blank placeholder; any explicit different venue is held. Only safe same-site dated detail links, plausible event times and specific art from the pinned venue account are accepted.',
];
$config['sources']['newmorning-paris']['format'] = 'venue-jsonld-calendar';
$config['sources']['newmorning-paris']['default_city'] = 'Paris';
$config['sources']['newmorning-paris']['default_venue_name'] = 'New Morning';
$config['sources']['newmorning-paris']['announced_offsets'] = true;
$config['sources']['newmorning-paris']['verified_venue_identity'] = [
    'names' => ['newmorning'], 'name' => 'New Morning',
    'country_code' => 'FR', 'country_names' => ['fr', 'france'],
    'city' => 'Paris', 'latitude' => 48.87306825765204,
    'longitude' => 2.3533229065468597,
    'document_url' => 'https://www.newmorning.com/informations',
];
$config['sources']['newmorning-paris']['adapter_note'] = 'The venue homepage publishes a first-party JSON-LD array of distinct future concerts, each with a same-host detail URL, New Morning name, 7-9 Rue des Petites Ecuries 75010 Paris address, coordinates and explicit local offset. The official information page and Paris tourist office independently corroborate the physical venue. Refresh remains bound to that venue; no separate event pages or inferred dates are counted as the calendar.';
$config['sources']['white-rock-hastings'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-22T18:00:00Z',
    'name' => 'The White Rock, Hastings — official calendar',
    'url' => 'https://whiterocktheatre.org.uk/wp-json/pgh-whatson/events',
    'format' => 'white-rock-public',
    'default_timezone' => 'Europe/London', 'default_country_code' => 'GB',
    'allowed_hosts' => ['whiterocktheatre.org.uk'],
    'ticket_hosts' => ['store.whiterocktheatre.org.uk'],
    'artwork_hosts' => ['whiterocktheatre.org.uk'],
    'verified_venue_identity' => [
        'names' => ['whiterocktheatre'], 'name' => 'White Rock Theatre',
        'country_code' => 'GB', 'country_names' => ['gb', 'uk', 'unitedkingdom'],
        'city' => 'Hastings', 'timezone' => 'Europe/London',
        'latitude' => 50.8537293, 'longitude' => 0.572269,
        'venue_address' => 'White Rock, Hastings TN34 1JX, United Kingdom',
    ],
    'adapter_note' => 'The theatre contact page states White Rock, Hastings TN34 1JX; an independent exact venue/postcode map search corroborates its coordinate. The first-party public whatson endpoint exposes dated show occurrences and its own detail and booking links. Only Main Auditorium and Studio 27 entries are accepted; ambiguous Other rooms are held.',
];
$config['sources']['portsmouth-guildhall'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-22T18:35:00Z',
    'name' => 'Portsmouth Guildhall — official calendar',
    'url' => 'https://portsmouthguildhall.org.uk/wp-json/pgh-whatson/events',
    'format' => 'guildhall-trust-public',
    'default_timezone' => 'Europe/London', 'default_country_code' => 'GB',
    'allowed_hosts' => ['portsmouthguildhall.org.uk', 'www.portsmouthguildhall.org.uk'],
    'ticket_hosts' => ['tickets.portsmouthguildhall.org.uk', 'studio.portsmouthguildhall.org.uk'],
    'artwork_hosts' => ['www.portsmouthguildhall.org.uk'],
    'verified_venue_identity' => [
        'names' => ['portsmouthguildhall'], 'name' => 'Portsmouth Guildhall',
        'country_code' => 'GB', 'country_names' => ['gb', 'uk', 'unitedkingdom'],
        'city' => 'Portsmouth', 'timezone' => 'Europe/London',
        'latitude' => 50.7979, 'longitude' => -1.0928,
        'venue_address' => 'Guildhall Square, Portsmouth PO1 2AB, United Kingdom',
    ],
    'adapter_note' => 'The official contact and venue pages state Guildhall Square PO1 2AB; independent postcode/building records corroborate the location. Its first-party whatson endpoint and same-site show pages carry dated performances. Main Auditorium, The Lens Studio and The Box are venue rooms; entries marked Other are held. Only the reviewed first-party box-office hosts are booking links.',
];
$config['sources']['zalgirio-arena'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-22T19:11:00Z',
    'name' => 'Žalgirio Arena — official Kaunas calendar',
    'url' => 'https://zalgirioarena.lt/renginiai',
    'format' => 'zalgirio-webflow',
    'default_timezone' => 'Europe/Vilnius', 'default_country_code' => 'LT',
    'default_city' => 'Kaunas', 'default_venue_name' => 'Žalgirio arena',
    'allowed_hosts' => ['zalgirioarena.lt'],
    'ticket_hosts' => ['www.bilietai.lt', 'zalgiris.koobin.com', 'kakava.lt',
        'www.medusa.lt', 'www.parodos.lt', 'ema.lt'],
    'artwork_hosts' => ['imagedelivery.net'],
    'verified_venue_identity' => [
        'names' => ['žalgirisarena', 'žalgirioarena', 'zalgirisarena'],
        'name' => 'Žalgiris Arena', 'country_code' => 'LT',
        'country_names' => ['lt', 'lithuania'], 'city' => 'Kaunas',
        'timezone' => 'Europe/Vilnius', 'latitude' => 54.89, 'longitude' => 23.914444,
        'venue_address' => 'Karaliaus Mindaugo pr. 50, LT-44334 Kaunas, Lithuania',
        'document_url' => 'https://zalgirioarena.lt/',
        'document_sha256' => '4eab3d2658297a213ddfe2fe17eb0f0e67d63df2e58a4282dfb194eb2250782b',
        'address_provider' => 'geoapify-reverse-v1',
    ],
    'adapter_note' => 'The official homepage prints Karaliaus Mindaugo pr. 50, LT-44334 Kaunas; its venue name, country, visible address and Wikidata coordinates passed independent reverse-map corroboration on 22 December 2026. The first-party paginated events list prints each card date, time and Žalgirio arena venue. Other venue cards and incomplete dates are held. Only reviewed ticket hosts and the arena image account are used.',
];
$config['sources']['mc93-bobigny'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-22T19:25:00Z',
    'name' => 'MC93 — official Bobigny performances',
    'url' => 'https://www.mc93.com/calendrier',
    'format' => 'mc93-public',
    'default_timezone' => 'Europe/Paris', 'default_country_code' => 'FR',
    'default_city' => 'Bobigny', 'default_venue_name' => 'MC93',
    'allowed_hosts' => ['www.mc93.com'],
    'ticket_hosts' => ['billetterie.mc93.com'],
    'artwork_hosts' => ['www.mc93.com'],
    'artwork_host_path_prefixes' => ['www.mc93.com' => '/sites/default/files/styles/teaser_'],
    'verified_venue_identity' => [
        'names' => ['mc93', 'mc93bobigny', 'maison de la culture de seine saint denis'],
        'name' => 'MC93', 'country_code' => 'FR', 'country_names' => ['fr', 'france'],
        'city' => 'Bobigny', 'timezone' => 'Europe/Paris',
        'latitude' => 48.9066, 'longitude' => 2.43951,
        'venue_address' => '9 Boulevard Lénine, 93000 Bobigny, France',
        'document_url' => 'https://www.mc93.com/',
        'independent_address_url' => 'https://www.tourisme93.com/mc93-affaire.html',
        'address_provider' => 'official-venue-and-independent-tourism-record-v1',
    ],
    'adapter_note' => 'The official site and Seine-Saint-Denis tourism office both print 9 Boulevard Lénine, 93000 Bobigny. The current first-party calendar prints each performance date, clock, room and booking link; the first-party programme links exact show pages to artwork. The venue JSON-LD appends Z to a displayed local clock, so the adapter requires those clocks to agree and applies the independently reviewed Europe/Paris venue timezone. Only three named MC93 rooms, exact same-site show links, official ticket host and same-site programme images are accepted.',
];
$config['sources']['georgia-theatre-athens'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-22T19:36:00Z',
    'name' => 'Georgia Theatre — official Athens calendar',
    'url' => 'https://www.georgiatheatre.com/calendar/',
    'format' => 'georgia-theatre-axs',
    'default_timezone' => 'America/New_York', 'default_country_code' => 'US',
    'default_city' => 'Athens', 'default_venue_name' => 'Georgia Theatre',
    'allowed_hosts' => ['www.georgiatheatre.com'],
    'ticket_hosts' => ['www.axs.com'],
    'artwork_hosts' => ['images.discovery-prod.axs.com'],
    'verified_venue_identity' => [
        'names' => ['georgiatheatre'],
        'name' => 'Georgia Theatre', 'country_code' => 'US',
        'country_names' => ['us', 'unitedstates'], 'city' => 'Athens',
        'timezone' => 'America/New_York', 'latitude' => 33.9586, 'longitude' => -83.3771,
        'venue_address' => '215 North Lumpkin Street, Athens, GA 30601, United States',
        'document_url' => 'https://www.georgiatheatre.com/getting-here/',
        'independent_address_url' => 'https://www.visitathensga.com/listing/georgia-theatre/408/',
        'address_provider' => 'official-venue-and-independent-tourism-record-v1',
    ],
    'adapter_note' => 'The official Georgia Theatre getting-here page and Visit Athens tourism listing agree on 215 N Lumpkin St, Athens. Its official calendar directly links the pinned AEG event JSON file. Every accepted feed entry must carry the exact Georgia Theatre venue ID, name, full address, country, timezone, a future ISO date agreeing with UTC, an event-specific AXS image, and an AXS ticket URL with the same event ID. Incomplete or conflicting entries are held.',
];
$config['sources']['tennessee-theatre-knoxville'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'name' => 'Tennessee Theatre — official Knoxville calendar',
    'url' => 'https://www.tennesseetheatre.com/events/',
    'format' => 'tennessee-theatre-public',
    'verified_at' => '2026-12-23T21:45:00Z',
    'default_timezone' => 'America/New_York', 'default_country_code' => 'US',
    'default_city' => 'Knoxville', 'default_venue_name' => 'Tennessee Theatre',
    'allowed_hosts' => ['www.tennesseetheatre.com'],
    'ticket_hosts' => ['www.tennesseetheatre.com'],
    'artwork_hosts' => ['www.tennesseetheatre.com', 's1.ticketm.net'],
    'artwork_host_path_prefixes' => [
        'www.tennesseetheatre.com' => '/assets/img/',
        's1.ticketm.net' => '/dam/a/',
    ],
    'adapter_note' => 'The official venue and Visit Knoxville both state 604 South Gay Street, Knoxville TN 37902. The adapter joins each single-date calendar card to its exact first-party detail page, requiring matching title, date, local start time, a single showing and event-specific image. Range dates, missing details and conflicting times are held. Production read-only import projected ten creates with zero errors on 23 December 2026; repeat live refresh must still be checked.',
];
$config['sources']['alamodome-san-antonio'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'name' => 'Alamodome — official San Antonio calendar',
    'url' => 'https://www.alamodome.com/events', 'format' => 'alamodome-public',
    'verified_at' => '2026-12-31T12:39:00Z',
    'default_timezone' => 'America/Chicago', 'default_country_code' => 'US',
    'default_city' => 'San Antonio', 'default_venue_name' => 'Alamodome',
    'allowed_hosts' => ['www.alamodome.com'], 'ticket_hosts' => ['www.alamodome.com'],
    'artwork_hosts' => ['www.alamodome.com'],
    'artwork_host_path_prefixes' => ['www.alamodome.com' => '/assets/img/'],
    'verified_venue_identity' => [
        'names' => ['alamodome'], 'name' => 'Alamodome', 'country_code' => 'US',
        'country_names' => ['us', 'unitedstates'], 'city' => 'San Antonio',
        'timezone' => 'America/Chicago', 'latitude' => 29.4169444, 'longitude' => -98.4788889,
        'venue_address' => '100 Montana Street, San Antonio, TX 78203, United States',
        'document_url' => 'https://www.alamodome.com/about-us/contact-us',
        'independent_address_url' => 'https://www.visitsanantonio.com/meeting-professionals/listing/alamodome/439/',
        'address_provider' => 'official-venue-and-visit-san-antonio-v1',
    ],
    'adapter_note' => 'The official Alamodome contact page and Visit San Antonio venue listing agree on 100 Montana Street. A read-only live projection on 31 December verified three distinct future first-party show pages and held two others. The adapter requires a matching title, month, day, local time, explicit detail-page year, venue address and event-specific image; booking returns to the official detail page.',
];
$config['sources']['kino-solln-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'name' => 'Kino Solln official programme',
    'url' => 'https://www.kinosolln.de/de/programm', 'format' => 'cineamo-programme',
    'verified_at' => '2026-12-31T13:14:00Z',
    'default_timezone' => 'Europe/Berlin', 'default_country_code' => 'DE',
    'default_city' => 'München', 'default_venue_name' => 'Kino Solln',
    'cineamo_cinema_id' => 1306,
    'allowed_hosts' => ['www.kinosolln.de'], 'ticket_hosts' => ['www.kinosolln.de'],
    'artwork_hosts' => ['image.tmdb.org', 'cdn.cineamo.com'],
    'artwork_host_path_prefixes' => ['image.tmdb.org' => '/t/p/original/',
        'cdn.cineamo.com' => ['/content-poster-image/', '/movie-customization-poster-image/']],
    'verified_venue_identity' => [
        'names' => ['kinosolln'], 'name' => 'Kino Solln', 'country_code' => 'DE',
        'country_names' => ['de', 'germany'], 'city' => 'München',
        'latitude' => 48.08078, 'longitude' => 11.52633,
        'document_url' => 'https://www.kinosolln.de/de/programm',
        'independent_location_url' => 'https://www.wikidata.org/wiki/Q50843555',
    ],
    'adapter_note' => 'The official first-party programme identifies Kino Solln and its München street address and coordinates. Wikidata Q50843555 independently names the same official host and coordinates. A read-only production preview normalized 83 distinct future showings with 83 specific posters and no claimed duplicates; enabled publication still needs its first completed refresh.',
];
$config['sources']['kinopark-aalen-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'name' => 'Kinopark Aalen official programme',
    'url' => 'https://www.kino-aa.de/de/programm', 'format' => 'cineamo-programme',
    'verified_at' => '2026-12-31T13:14:00Z',
    'default_timezone' => 'Europe/Berlin', 'default_country_code' => 'DE',
    'default_city' => 'Aalen', 'default_venue_name' => 'Kinopark Aalen',
    'cineamo_cinema_id' => 646,
    'allowed_hosts' => ['www.kino-aa.de'], 'ticket_hosts' => ['www.kino-aa.de'],
    'artwork_hosts' => ['image.tmdb.org', 'cdn.cineamo.com'],
    'artwork_host_path_prefixes' => ['image.tmdb.org' => '/t/p/original/',
        'cdn.cineamo.com' => ['/content-poster-image/', '/movie-customization-poster-image/']],
    'verified_venue_identity' => [
        'names' => ['kinoparkaalen'], 'name' => 'Kinopark Aalen', 'country_code' => 'DE',
        'country_names' => ['de', 'germany'], 'city' => 'Aalen',
        'latitude' => 48.84726, 'longitude' => 10.09489,
        'document_url' => 'https://www.kino-aa.de/de/programm',
        'independent_location_url' => 'https://www.wikidata.org/wiki/Q50842277',
    ],
    'adapter_note' => 'The official first-party programme identifies Kinopark Aalen and its Aalen street address and coordinates. Wikidata Q50842277 independently names the same official host and nearby coordinates. A read-only production preview normalized 141 distinct future showings with 141 specific posters and no claimed duplicates; enabled publication still needs its first completed refresh.',
];
$config['sources']['qncc-ar-rayyan'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-24T18:45:00Z',
    'name' => 'Qatar National Convention Centre — official calendar',
    'url' => 'https://www.qncc.qa/event-calendar', 'format' => 'qncc-public',
    'default_timezone' => 'Asia/Qatar', 'default_country_code' => 'QA',
    'default_city' => 'Ar Rayyan', 'default_venue_name' => 'Qatar National Convention Centre',
    'allowed_hosts' => ['www.qncc.qa'], 'ticket_hosts' => ['www.qncc.qa'],
    'artwork_hosts' => ['static.wixstatic.com'],
    'artwork_host_path_prefixes' => ['static.wixstatic.com' => '/media/'],
    'verified_venue_identity' => [
        'names' => ['qatarnationalconventioncentreexhibitionhall3', 'qatarnationalconventioncentreexhibitionhall8', 'qatarnationalconventioncentreexhibitionhall9'],
        'name' => 'Qatar National Convention Centre', 'country_code' => 'QA',
        'country_names' => ['qa', 'qatar'], 'city' => 'Ar Rayyan',
        'timezone' => 'Asia/Qatar', 'latitude' => 25.3219654, 'longitude' => 51.4372725,
        'venue_address' => 'Al Luqta Street, Education City, Ar Rayyan, Qatar',
        'document_url' => 'https://www.qncc.qa/visitors/find-qncc',
        'independent_address_url' => 'https://www.qf.org.qa/community/qatar-national-convention-centre',
        'address_provider' => 'official-venue-and-qatar-foundation-v1',
    ],
    'adapter_note' => 'Official QNCC calendar publishes bounded Wix event records with exact UTC clock, Asia/Qatar zone, named Exhibition Hall, coordinates, image and detail slug. The reader checks each detail page canonical title, local date, time, hall and same event image. Past start dates and contradictory details are held. Qatar Foundation independently confirms the venue in Ar-Rayyan. Production dry run projected two complete events with no duplicates or importer errors; repeat live refresh is required before counting.',
];
$config['sources']['fonda-theatre-los-angeles'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-22T19:45:00Z',
    'name' => 'Fonda Theatre — official Los Angeles calendar',
    'url' => 'https://www.fondatheatre.com/',
    'format' => 'aeg-official-calendar',
    'aeg_feed_url' => 'https://aegwebprod.blob.core.windows.net/json/events/18/events.json',
    'aeg_venue_id' => '120969',
    'aeg_feed_address_line' => '6126 Hollywood Boulevard, Los Angeles, CA 90028',
    'default_timezone' => 'America/Los_Angeles', 'default_country_code' => 'US',
    'default_city' => 'Los Angeles', 'default_venue_name' => 'Fonda Theatre',
    'allowed_hosts' => ['www.fondatheatre.com'],
    'ticket_hosts' => ['www.axs.com'],
    'artwork_hosts' => ['images.discovery-prod.axs.com'],
    'verified_venue_identity' => [
        'names' => ['fondatheatre'],
        'name' => 'Fonda Theatre', 'country_code' => 'US',
        'country_names' => ['us', 'unitedstates'], 'city' => 'Los Angeles',
        'timezone' => 'America/Los_Angeles', 'latitude' => 34.1016, 'longitude' => -118.323,
        'venue_address' => '6126 Hollywood Boulevard, Los Angeles, CA 90028, United States',
        'document_url' => 'https://www.fondatheatre.com/faq/',
        'independent_address_url' => 'https://www.axs.com/venues/120969/fonda-theatre-los-angeles-tickets',
        'address_provider' => 'official-venue-and-independent-ticketing-record-v1',
    ],
    'adapter_note' => 'The official Fonda Theatre FAQ and independent AXS venue listing agree on 6126 Hollywood Boulevard, Los Angeles. The official homepage links its pinned AEG event file. Each accepted entry requires exact Fonda venue ID, full address, country, Los Angeles timezone, future date agreeing with UTC, specific AXS artwork and matching official AXS ticket ID. Missing artwork or contradictory metadata stays held.',
];
$config['sources']['the-novo-los-angeles'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-22T19:57:00Z',
    'name' => 'The Novo — official Los Angeles calendar',
    'url' => 'https://www.thenovodtla.com/',
    'format' => 'aeg-official-calendar',
    'aeg_feed_url' => 'https://aegwebprod.blob.core.windows.net/json/events/17/events.json',
    'aeg_venue_id' => '101912',
    'aeg_feed_address_line' => '800 W Olympic Blvd, Los Angeles, CA 90015',
    'default_timezone' => 'America/Los_Angeles', 'default_country_code' => 'US',
    'default_city' => 'Los Angeles', 'default_venue_name' => 'The Novo',
    'allowed_hosts' => ['www.thenovodtla.com'],
    'ticket_hosts' => ['www.axs.com'],
    'artwork_hosts' => ['images.discovery-prod.axs.com'],
    'verified_venue_identity' => [
        'names' => ['thenovo'], 'name' => 'The Novo', 'country_code' => 'US',
        'country_names' => ['us', 'unitedstates'], 'city' => 'Los Angeles',
        'timezone' => 'America/Los_Angeles', 'latitude' => 34.04467, 'longitude' => -118.26536,
        'venue_address' => '800 W Olympic Blvd, Los Angeles, CA 90015, United States',
        'document_url' => 'https://www.thenovodtla.com/venue-info/',
        'independent_address_url' => 'https://culture.lacity.gov/venue/the-novo',
        'coordinate_source_url' => 'https://mapcarta.com/N11077192280',
        'address_provider' => 'official-venue-government-address-and-independent-map-v1',
    ],
    'adapter_note' => 'The official venue page and City of Los Angeles Cultural Affairs agree on 800 W Olympic Boulevard. The venue homepage links its pinned AEG event file. AXS lists the same venue ID and current shows. Exact venue ID, address, local timezone, future UTC agreement, event-specific AXS raster artwork and matching ticket ID are required; incomplete entries stay held.',
];
$config['sources']['riviera-theatre-north-tonawanda'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-23T12:08:00Z',
    'name' => 'Riviera Theatre — official North Tonawanda calendar',
    'url' => 'https://www.rivieratheatre.org/events',
    'format' => 'riviera-webflow',
    'default_timezone' => 'America/New_York', 'default_country_code' => 'US',
    'default_city' => 'North Tonawanda', 'default_venue_name' => 'Riviera Theatre',
    'allowed_hosts' => ['www.rivieratheatre.org'],
    'ticket_hosts' => ['ci.ovationtix.com'],
    'artwork_hosts' => ['cdn.prod.website-files.com'],
    'artwork_host_path_prefixes' => ['cdn.prod.website-files.com' => '/6ace260867720d8933eeb3a1/'],
    'verified_venue_identity' => [
        'names' => ['rivieratheatre'], 'name' => 'Riviera Theatre', 'country_code' => 'US',
        'country_names' => ['us', 'unitedstates'], 'city' => 'North Tonawanda',
        'timezone' => 'America/New_York', 'latitude' => 43.023737, 'longitude' => -78.877104,
        'venue_address' => '67 Webster Street, North Tonawanda, NY 14120, United States',
        'document_url' => 'https://www.rivieratheatre.org/contact',
        'document_sha256' => '62c420f7ca3a81c7d0e835bff580991f63e34d9af021b592e7a001c1f107848f',
        'independent_address_url' => 'https://mapcarta.com/29323888',
        'address_provider' => 'official-contact-and-independent-map-v1',
    ],
    'adapter_note' => 'The official contact page and an independent map agree on 67 Webster Street, North Tonawanda. Only official event cards with explicit date, show time, same-site detail URL, title-matched artwork, and reviewed OvationTix links pass. The optional calendar-link widget has stale dates and is never used as event evidence.',
];

$config['sources']['theater-anklam-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-23T12:50:00Z',
    'name' => 'Theater Anklam — official Vorpommersche Landesbühne calendar',
    'url' => 'https://vorpommersche-landesbuehne.de/theater-anklam',
    'format' => 'anklam-rsc',
    'default_timezone' => 'Europe/Berlin', 'default_country_code' => 'DE',
    'default_city' => 'Anklam', 'default_venue_name' => 'Theater Anklam',
    'allowed_hosts' => ['vorpommersche-landesbuehne.de'],
    'ticket_hosts' => ['shop.vorpommersche-landesbuehne.de'],
    'artwork_hosts' => ['a.storyblok.com'],
    'artwork_host_path_prefixes' => ['a.storyblok.com' => '/f/288080539997153/'],
    'verified_venue_identity' => [
        'names' => ['theateranklam'], 'name' => 'Theater Anklam', 'country_code' => 'DE',
        'country_names' => ['de', 'germany', 'deutschland'], 'city' => 'Anklam',
        'timezone' => 'Europe/Berlin', 'latitude' => 53.8516, 'longitude' => 13.678,
        'venue_address' => 'Leipziger Allee 34, 17389 Anklam, Germany',
        'document_url' => 'https://vorpommersche-landesbuehne.de/theater-anklam',
        'independent_address_url' => 'https://www.anklam.de/Leben-in-Anklam/Adressen/Suchverzeichnis/Vorpommersche-Landesb%C3%BChne-Anklam.php?FID=542.267.1&ModID=9',
        'address_provider' => 'official-publisher-and-city-directory-v1',
    ],
    'adapter_note' => 'Only the first-party venue page and explicit Theater Anklam / Anklam rows pass. Other publisher stages are held. Each row needs a valid local start/end, UUID, official ticket and a production-specific Storyblok image. The City of Anklam independently confirms Leipziger Allee 34.',
];

$config['sources']['pumpwerk-wilhelmshaven-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-23T13:00:00Z',
    'name' => 'Kulturzentrum Pumpwerk — official Wilhelmshaven programme',
    'url' => 'https://www.pumpwerk.de/',
    'pages' => ['https://www.pumpwerk.de/', 'https://www.pumpwerk.de/programm/soziokultur', 'https://www.pumpwerk.de/programm/kleinkunst'],
    'format' => 'pumpwerk-public',
    'default_timezone' => 'Europe/Berlin', 'default_country_code' => 'DE',
    'default_city' => 'Wilhelmshaven', 'default_venue_name' => 'Kulturzentrum Pumpwerk',
    'allowed_hosts' => ['www.pumpwerk.de'],
    'ticket_hosts' => ['www.pumpwerk.de'],
    'artwork_hosts' => ['img.destination.one'],
    'artwork_host_path_prefixes' => ['img.destination.one' => '/remote/.webp'],
    'verified_venue_identity' => [
        'names' => ['kulturzentrumpumpwerk'], 'name' => 'Kulturzentrum Pumpwerk', 'country_code' => 'DE',
        'country_names' => ['de', 'germany', 'deutschland'], 'city' => 'Wilhelmshaven',
        'timezone' => 'Europe/Berlin', 'latitude' => 53.5138, 'longitude' => 8.11395,
        'venue_address' => 'Banter Deich 1a, 26382 Wilhelmshaven, Germany',
        'document_url' => 'https://www.pumpwerk.de/kontakt',
        'independent_address_url' => 'https://www.wilhelmshaven.de/Themen/16971-Kulturzentrum-Pumpwerk.html?pid=289',
        'address_provider' => 'official-contact-and-wilhelmshaven-city-directory-v1',
    ],
    'adapter_note' => 'Only official event cards naming Kulturzentrum Pumpwerk at Banter Deich 1a pass. Each requires a dated local start, official same-host event detail and event-specific destination.one image. Venue coordinates come from the previously held Wikidata candidate; the city independently confirms the address.',
];

$config['sources']['ordway-saint-paul-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-23T14:35:00Z',
    'name' => 'Ordway Center for the Performing Arts official calendar',
    'url' => 'https://ordway.org/events/', 'format' => 'venue-index-jsonld',
    'default_timezone' => 'America/Chicago', 'default_country_code' => 'US',
    'default_city' => 'Saint Paul', 'allow_local_datetime' => true,
    'allowed_hosts' => ['ordway.org'], 'ticket_hosts' => ['boxoffice.ordway.org'],
    'artwork_hosts' => ['images.ctfassets.net'],
    'artwork_host_path_prefixes' => ['images.ctfassets.net' => '/won472nmlkwa/'],
    'verified_venue_identity' => [
        'names' => ['ordwaymusictheater', 'ordwayconcerthall'],
        'name' => 'Ordway Center for the Performing Arts', 'country_code' => 'US',
        'country_names' => ['us', 'unitedstates', 'unitedstatesofamerica'],
        'city' => 'Saint Paul', 'timezone' => 'America/Chicago',
        'latitude' => 44.9448, 'longitude' => -93.0982,
        'venue_address' => '345 Washington Street, Saint Paul, MN 55102, United States',
        'document_url' => 'https://ordway.org/visit/directions-parking/',
        'independent_address_url' => 'https://www.ag.state.mn.us/Charity/Search/CHR_GeneralInfo.asp?FederalID=411428998&Yr=CURR&cmdSearch=View',
        'address_provider' => 'official-directions-and-minnesota-charity-registry-v1',
    ],
    'adapter_note' => 'Only same-host event detail pages linked by the official calendar and containing explicit future TheaterEvent records for the two Ordway halls pass. Local wall times use verified Saint Paul timezone. Minnesota Attorney General registry independently confirms the 345 Washington Street address. The official event pages print event-specific artwork and first-party box office URLs; archive/navigation links without valid upcoming events remain held.',
];

$config['sources']['shanklin-theatre-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-23T15:00:00Z',
    'name' => 'Shanklin Theatre official performances',
    'url' => 'https://shanklintheatre.com/whats-on/', 'format' => 'shanklin-public',
    'default_timezone' => 'Europe/London', 'default_country_code' => 'GB',
    'default_city' => 'Shanklin', 'default_venue_name' => 'Shanklin Theatre',
    'allowed_hosts' => ['shanklintheatre.com'], 'ticket_hosts' => ['shanklintheatre.ticketsolve.com'],
    'artwork_hosts' => ['shanklintheatre.com'],
    'artwork_host_path_prefixes' => ['shanklintheatre.com' => '/wp-content/uploads/'],
    'adapter_note' => 'Only first-party cards naming Shanklin Theatre as venue 89, with a specific future performance, same-host detail and artwork, and a Ticketsolve booking link pass. The official directions page and Visit Isle of Wight corroborate Prospect Road, Shanklin, PO37 6AJ. Cards for other or unnamed venues remain held.',
];

$config['sources']['silverbird-accra-mall-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-23T14:00:00Z',
    'name' => 'Silverbird Cinemas Accra Mall official weekly screenings',
    'url' => 'https://silverbirdcinemas.com/cinema/accra/', 'format' => 'silverbird-weekly',
    'default_timezone' => 'Africa/Accra', 'default_country_code' => 'GH',
    'default_city' => 'Accra', 'default_venue_name' => 'Silverbird Cinemas, Accra Mall',
    'allowed_hosts' => ['silverbirdcinemas.com'], 'ticket_hosts' => ['prod-sb.fusionintel.io'],
    'artwork_hosts' => ['silverbirdcinemas.com'],
    'artwork_host_path_prefixes' => ['silverbirdcinemas.com' => '/wp-content/uploads/'],
    'adapter_note' => 'Official dated venue page and movie cards; Accra Mall independently lists Silverbird Cinemas as tenant FF1-FF2. Coming-soon, undated and sold-out showtimes are excluded. One entry represents a film at this cinema on one announced day.',
];
$config['sources']['silverbird-west-hills-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-23T14:00:00Z',
    'name' => 'Silverbird Cinemas West Hills official weekly screenings',
    'url' => 'https://silverbirdcinemas.com/cinema/westhills/', 'format' => 'silverbird-weekly',
    'default_timezone' => 'Africa/Accra', 'default_country_code' => 'GH',
    'default_city' => 'Accra', 'default_venue_name' => 'Silverbird Cinemas, West Hills Mall',
    'allowed_hosts' => ['silverbirdcinemas.com'], 'ticket_hosts' => ['prod-sb.fusionintel.io'],
    'artwork_hosts' => ['silverbirdcinemas.com'],
    'artwork_host_path_prefixes' => ['silverbirdcinemas.com' => '/wp-content/uploads/'],
    'adapter_note' => 'Official dated venue page and movie cards; West Hills Mall independently lists Silverbird as tenant 157. Coming-soon, undated and sold-out showtimes are excluded. One entry represents a film at this cinema on one announced day.',
];

foreach ([
    'silverbird-galleria-lagos-official' => ['galleria', 'Silverbird Galleria, Victoria Island', 'Lagos', 'MTN Nigeria lists its store at Silverbird Galleria, 133 Ahmadu Bello Way.'],
    'silverbird-ikeja-city-mall-official' => ['ikeja', 'Silverbird Cinemas, Ikeja City Mall', 'Ikeja', 'The Ikeja City Mall operator identifies its in-mall Silverbird cinema.'],
    'silverbird-jabi-lake-mall-official' => ['jabi', 'Silverbird Cinemas, Jabi Lake Mall', 'Abuja', 'The Jabi Lake Mall property manager identifies Silverbird as an anchor cinema.'],
    'silverbird-galaxy-kaduna-official' => ['kaduna', 'Silverbird Cinemas, Galaxy Mall, Kaduna', 'Kaduna', 'Cvent independently lists the Silverbird cinema at 22 Waff Road, Kaduna.'],
    'silverbird-sec-abuja-official' => ['sec-abuja', 'Silverbird Entertainment Centre, Abuja', 'Abuja', 'Independent local venue and business listings corroborate Plot 1161 Memorial Drive, Abuja.'],
] as $key => [$slug, $venueName, $city, $evidence]) {
    $config['sources'][$key] = [
        'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
        'verified_at' => '2026-12-23T14:10:00Z',
        'name' => $venueName.' official weekly screenings',
        'url' => 'https://silverbirdcinemas.com/cinema/'.$slug.'/', 'format' => 'silverbird-weekly',
        'default_timezone' => 'Africa/Lagos', 'default_country_code' => 'NG',
        'default_city' => $city, 'default_venue_name' => $venueName,
        'allowed_hosts' => ['silverbirdcinemas.com'], 'ticket_hosts' => ['silverbirdcinemas.com'],
        'artwork_hosts' => ['silverbirdcinemas.com'],
        'artwork_host_path_prefixes' => ['silverbirdcinemas.com' => '/wp-content/uploads/'],
        'adapter_note' => 'Only the exact first-party dated branch page and movie cards are accepted. '.$evidence.' The publisher links its first-party booking page. Coming-soon, undated and sold-out showtimes remain held.',
    ];
}

$config['sources']['zenith-caen-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-23T17:00:00Z',
    'name' => 'Zénith de Caen official performances',
    'url' => 'https://zenith-caen.fr/', 'format' => 'zenith-caen-public',
    'default_timezone' => 'Europe/Paris', 'default_country_code' => 'FR',
    'default_city' => 'Caen', 'default_venue_name' => 'Zénith de Caen',
    'allowed_hosts' => ['zenith-caen.fr'], 'ticket_hosts' => ['zenith-caen.fr'],
    'artwork_hosts' => ['zenith-caen.fr'],
    'artwork_host_path_prefixes' => ['zenith-caen.fr' => '/app/uploads/'],
    'adapter_note' => 'Only exact first-party dated show cards with one future local time, a same-host event detail, and a specific first-party poster pass. The venue directions page and City of Caen directory independently identify Zénith de Caen at 6 Rue Joseph Philippon, 14000 Caen. Ambiguous multiple showtimes and cancelled or postponed cards remain held. A production dry run predicted 96 new listings with no review or duplicate conflicts.',
];

$config['sources']['casa-da-musica-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-23T19:45:30Z',
    'name' => 'Casa da Música official session agenda',
    'url' => 'https://casadamusica.com/agenda/', 'format' => 'casa-da-musica-public',
    'default_timezone' => 'Europe/Lisbon', 'default_country_code' => 'PT',
    'default_city' => 'Porto', 'default_venue_name' => 'Casa da Música',
    'allowed_hosts' => ['casadamusica.com'], 'ticket_hosts' => ['casadamusica.com'],
    'artwork_hosts' => ['casadamusica.com'],
    'artwork_host_path_prefixes' => ['casadamusica.com' => '/wp-content/uploads/'],
    'adapter_note' => 'The official five-page agenda exposes exact session timestamps, named Casa da Música rooms, first-party event detail pages, specific first-party artwork, and same-host booking links. A live read-only PHP parse on 23 December 2026 validated 58 distinct upcoming rows and held two incomplete cards. Count this source as healthy only after a clean full production refresh and approved future listings.',
];

$config['sources']['tnp-villeurbanne-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-23T20:15:00Z',
    'name' => 'Théâtre National Populaire official performances',
    'url' => 'https://www.tnp-villeurbanne.com/agenda/', 'format' => 'tnp-villeurbanne-public',
    'default_timezone' => 'Europe/Paris', 'default_country_code' => 'FR',
    'default_city' => 'Villeurbanne', 'default_venue_name' => 'Théâtre National Populaire',
    'allowed_hosts' => ['www.tnp-villeurbanne.com'],
    'ticket_hosts' => ['www.tnp-villeurbanne.com'],
    'artwork_hosts' => ['www.tnp-villeurbanne.com'],
    'artwork_host_path_prefixes' => ['www.tnp-villeurbanne.com' => '/app/uploads/'],
    'adapter_note' => 'The official agenda gives exact date, time, hall and show links; each selected show must match its first-party detail title and artwork. The official infos-pratiques page identifies both halls and the physical entrance at 8 Place Lazare-Goujon, 69100 Villeurbanne. Only sessions explicitly naming one of those halls pass. Bounded detail fetches and a two-day cache prevent an unbounded crawl. Booking leads to the reviewed first-party show page only when an exact Themisweb action is visible. Production read-only verified-source dry run on 23 December 2026 projected 73 creates, no importer errors, and three incomplete cards held; count only after a clean full refresh.',
];

$config['sources']['movistar-arena-madrid-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-23T20:36:00Z',
    'name' => 'Movistar Arena Madrid official programme',
    'url' => 'https://www.movistararena.es/programacion/?venue=arena',
    'format' => 'movistar-arena-public',
    'default_timezone' => 'Europe/Madrid', 'default_country_code' => 'ES',
    'default_city' => 'Madrid', 'default_venue_name' => 'Movistar Arena',
    'allowed_hosts' => ['www.movistararena.es'],
    'ticket_hosts' => ['www.movistararena.es'],
    'artwork_hosts' => ['www.movistararena.es'],
    'artwork_host_path_prefixes' => ['www.movistararena.es' => '/assets/generated/'],
    'adapter_note' => 'The official filtered programme gives one card per explicitly dated Movistar Arena Madrid session, with an ISO timestamp, matching printed date and clock, same-host event detail and same-card first-party poster. Range dates, N/D times, other venues, cancelled and postponed cards are held. The official help page gives Avenida Felipe II, s/n, Madrid; the official event detail gives the 28009 postcode. Booking points to the first-party detail only when the card itself advertises buying tickets. Production read-only verified-source dry run on 23 December 2026 projected 98 creates, no importer errors, and 33 incomplete or ambiguous cards held; count only after a clean full refresh.',
];

$config['sources']['beacon-arts-centre-spektrix'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'name' => 'Beacon Arts Centre official programme',
    'url' => 'https://www.beaconartscentre.co.uk/whats-on/',
    'pages' => [
        'https://www.beaconartscentre.co.uk/whats-on/page/2/',
        'https://www.beaconartscentre.co.uk/whats-on/page/3/',
        'https://www.beaconartscentre.co.uk/whats-on/page/4/',
        'https://www.beaconartscentre.co.uk/whats-on/page/5/',
    ],
    'format' => 'verified-spektrix-venue', 'spektrix_client' => 'beaconartscentre',
    'spektrix_venue_id' => '201AGBHDRLQHNHPHKKMPKLGPMDRDTDMVL',
    'spektrix_venue_address' => 'Custom House Quay, Greenock, PA15 1HJ',
    'default_timezone' => 'Europe/London', 'default_country_code' => 'GB',
    'default_city' => 'Greenock', 'default_venue_name' => 'Beacon Arts Centre',
    'verified_at' => '2026-12-23T20:00:00Z',
    'allowed_hosts' => ['www.beaconartscentre.co.uk'], 'ticket_hosts' => ['www.beaconartscentre.co.uk'],
    'artwork_hosts' => ['system.spektrix.com'],
    'artwork_host_path_prefixes' => ['system.spektrix.com' => '/beaconartscentre/files/'],
    'adapter_note' => 'Official programme links Spektrix client beaconartscentre; the public venue API confirms Beacon Arts Centre at Custom House Quay, Greenock, PA15 1HJ. Production read-only dry run on 23 December 2026 projected 22 first-page creates with no importer errors. Only first-party linked event details and exact future noncancelled instances with venue-plan and specific account image proof qualify.',
];
$config['sources']['citizens-theatre-spektrix'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'name' => 'Citizens Theatre official programme',
    'url' => 'https://citz.co.uk/whats-on/',
    'format' => 'verified-spektrix-venue', 'spektrix_client' => 'citizenstheatre',
    'spektrix_venue_id' => '1001ADGKSHLJDTDBJQTBMGLLJRLBJCMNN',
    'spektrix_venue_address' => '119 Gorbals Street, G5 9DS',
    'default_timezone' => 'Europe/London', 'default_country_code' => 'GB',
    'default_city' => 'Glasgow', 'default_venue_name' => 'Citizens Theatre',
    'verified_at' => '2026-12-23T20:00:00Z',
    'allowed_hosts' => ['citz.co.uk'], 'ticket_hosts' => ['citz.co.uk'],
    'artwork_hosts' => ['system.spektrix.com'],
    'artwork_host_path_prefixes' => ['system.spektrix.com' => '/citizenstheatre/files/'],
    'adapter_note' => 'Official programme links Spektrix client citizenstheatre; the public venue API confirms Citizens Theatre at 119 Gorbals Street, G5 9DS. Production read-only dry run on 23 December 2026 projected 38 creates with no importer errors and held two incomplete records. Only first-party linked event details and exact future noncancelled instances with venue-plan and specific account image proof qualify.',
];

foreach ([
    'folies-bergere-hubber' => [
        'host' => 'www.foliesbergere.com', 'name' => 'Folies Bergère',
        'site' => 'hubber_site_foliesbergere8',
        'address_proof' => 'The official directions page gives 32 Rue Richer, 75009 Paris.',
    ],
    'casino-de-paris-hubber' => [
        'host' => 'www.casinodeparis.fr', 'name' => 'Casino de Paris',
        'site' => 'hubber_site_casinodeparis8',
        'address_proof' => 'The official contact page gives 16 rue de Clichy, 75009 Paris.',
    ],
] as $key => $venue) {
    $host = $venue['host'];
    $config['sources'][$key] = [
        'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
        'verified_at' => '2026-12-23T18:35:00Z',
        'name' => $venue['name'].' official meeting calendar',
        'url' => 'https://'.$host.'/fr', 'format' => 'hubber-venue-public',
        'default_timezone' => 'Europe/Paris', 'default_country_code' => 'FR',
        'default_city' => 'Paris', 'default_venue_name' => $venue['name'],
        'allowed_hosts' => [$host], 'ticket_hosts' => [$host], 'artwork_hosts' => [$host],
        'artwork_host_path_prefixes' => [$host => '/sites/'.$venue['site'].'/files/'],
        'adapter_note' => 'Only first-party Hubber show pages and their exact dated meeting JSON are accepted. '
            .$venue['address_proof'].' The first-party show banner is matched to the title and venue; '
            .'unannounced end times remain to be confirmed.',
    ];
}

$config['sources']['bangalore-international-centre-arts'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'name' => 'Bangalore International Centre official arts calendar',
    'url' => 'https://bangaloreinternationalcentre.org/events/?ical=1',
    'format' => 'ics', 'organizer_calendar' => true,
    'verified_at' => '2026-12-23T21:40:00Z',
    'default_timezone' => 'Asia/Kolkata', 'default_country_code' => 'IN',
    'default_city' => 'Bengaluru', 'default_venue_name' => 'Bangalore International Centre',
    'organizer_required_location_prefix' => 'Bangalore International Centre, 7, 4th Main Road, Domlur II Stage',
    'allowed_hosts' => ['bangaloreinternationalcentre.org'],
    'ticket_hosts' => ['bangaloreinternationalcentre.org'],
    'artwork_hosts' => ['bangaloreinternationalcentre.org'],
    'include_categories' => [
        'Culture,Heritage,History,Music', 'Film', 'Music,Performing Arts',
        'Sustainability,Visual Arts', 'Heritage,Music,Performing Arts',
    ],
    'adapter_note' => 'The official events page links its same-host iCalendar feed. Only reviewed film, music, performing and visual arts categories with exact future times, physical BIC venue, same-host detail and specific artwork may publish. Other talks, politics and incomplete entries remain excluded. Production read-only import projected seven creates with zero errors on 23 December 2026; repeat live refresh must still be checked.',
];
$config['sources']['city-recital-hall-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-23T21:45:00Z',
    'name' => 'City Recital Hall official performance calendar',
    'url' => \App\Services\EventSources\CityRecitalHallCalendar::URL,
    'format' => 'city-recital-hall-public',
    'default_timezone' => 'Australia/Sydney', 'default_country_code' => 'AU',
    'default_city' => 'Sydney', 'default_venue_name' => 'City Recital Hall',
    'allowed_hosts' => ['www.cityrecitalhall.com'],
    'ticket_hosts' => ['www.cityrecitalhall.com'],
    'artwork_hosts' => ['www.cityrecitalhall.com'],
    'artwork_host_path_prefixes' => ['www.cityrecitalhall.com' => '/media/'],
    'verified_venue_identity' => [
        'names' => ['cityrecitalhall'], 'name' => 'City Recital Hall',
        'country_code' => 'AU', 'country_names' => ['au', 'australia'],
        'city' => 'Sydney', 'latitude' => -33.867, 'longitude' => 151.208,
    ],
    'adapter_note' => 'Official venue visit page confirms 2 Angel Place, Sydney. Only the publisher\'s '
        .'public upcoming WhatsOn API items for its exact venue ID, timed performances, official detail URLs '
        .'and event-specific /media/ artwork are accepted. Offsite venues, missing dates/art and incomplete '
        .'pagination remain held. Production read-only import projected 114 creates with zero errors on 23 December 2026; repeat live refresh must still be checked.',
];

$config['sources']['afas-live-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-23T22:15:00Z',
    'name' => 'AFAS Live official performance calendar',
    'url' => \App\Services\EventSources\AfasLiveCalendar::URL,
    'format' => 'afas-live-public',
    'default_timezone' => 'Europe/Amsterdam', 'default_country_code' => 'NL',
    'default_city' => 'Amsterdam', 'default_venue_name' => 'AFAS Live',
    'allowed_hosts' => ['www.afaslive.nl'],
    'ticket_hosts' => ['www.afaslive.nl'],
    'artwork_hosts' => ['www.afaslive.nl'],
    'artwork_host_path_prefixes' => ['www.afaslive.nl' => '/files/Agenda/'],
    'adapter_note' => 'Official venue route page confirms '
        .'Johan Cruijff Boulevard 590, 1101 DS Amsterdam. Only exact timed index cards whose current '
        .'same-host detail confirms title, date/time and event-specific first-party image are projected. '
        .'Unknown times, stale reused slugs and incomplete details remain held. At most eight distinct show '
        .'details are fetched per refresh, with one-day cache. No ticket destination is inferred. Production '
        .'dry run projected twenty complete events with no duplicates or importer errors; repeat live refresh is required before counting.',
];

$config['sources']['hota-music-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-23T22:00:00Z',
    'name' => 'HOTA official Gold Coast music calendar',
    'url' => \App\Services\EventSources\HotaMusicCalendar::URL,
    'format' => 'hota-music-public',
    'default_timezone' => 'Australia/Brisbane', 'default_country_code' => 'AU',
    'default_city' => 'Gold Coast', 'default_venue_name' => 'HOTA - Home of the Arts',
    'allowed_hosts' => ['hota.com.au'], 'ticket_hosts' => ['hota.com.au'],
    'artwork_hosts' => ['hota.com.au'],
    'artwork_host_path_prefixes' => ['hota.com.au' => ['/api/img/', '/uploads/']],
    'verified_venue_identity' => [
        'names' => ['hotahomeofthearts'], 'name' => 'HOTA - Home of the Arts',
        'country_code' => 'AU', 'country_names' => ['au', 'australia'],
        'city' => 'Gold Coast', 'latitude' => -28.0015, 'longitude' => 153.416,
    ],
    'adapter_note' => 'The official contact page verifies 135 Bundall Road, Surfers Paradise. '
        .'Only five bounded music-category pages and their same-host event details are read. '
        .'An exact on-site room, publisher address, show date, local ticket time and specific HOTA artwork '
        .'are required. Recurring and offsite shows stay held. Production dry run projected sixteen complete '
        .'events across four batches with no duplicates or importer errors; repeat live refresh is required before counting.',
];


$config['sources']['auditorio-nacional-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-24T18:00:00Z',
    'name' => 'Auditorio Nacional official Mexico City programme',
    'url' => \App\Services\EventSources\AuditorioNacionalCalendar::URL,
    'format' => 'auditorio-nacional-public',
    'default_timezone' => 'America/Mexico_City', 'default_country_code' => 'MX',
    'default_city' => 'Mexico City', 'default_venue_name' => 'Auditorio Nacional',
    'allowed_hosts' => ['www.auditorio.com.mx'],
    'ticket_hosts' => ['www.auditorio.com.mx'],
    'artwork_hosts' => ['www.auditorio.com.mx', 'imagenes.auditorio.com.mx'],
    'artwork_host_path_prefixes' => [
        'www.auditorio.com.mx' => '/assets/images/cartelera/',
        'imagenes.auditorio.com.mx' => '/assets/images/cartelera/',
    ],
    'adapter_note' => 'The complete official sitemap passed bounded production read-only previews with 52 future '
        .'venue-bound publishable performances, zero duplicates or importer errors, and the source and event '
        .'tables unchanged. A full live refresh and repeat are still required before it is counted. The sitemap supplies '
        .'only same-host 2027 detail leads. The reader requires a matching first-party title, on-site Auditorio '
        .'Nacional venue, its official Paseo de la Reforma 50 address, specific first-party poster, printed '
        .'date/time and the publisher calendar-link start. The page mislabels its two-hour end as startDate; '
        .'this exact discrepancy is required, while other conflicts and Met satellite screenings are held. '
        .'At most eighty detail leads are processed in twenty resumable four-detail batches.',
];

$config['sources']['teatro-colon-main-hall-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-24T19:20:00Z',
    'name' => 'Teatro Colón official main-hall season',
    'url' => \App\Services\EventSources\TeatroColonCalendar::URL,
    'format' => 'teatro-colon-public',
    'default_timezone' => 'America/Argentina/Buenos_Aires',
    'default_country_code' => 'AR', 'default_city' => 'Buenos Aires',
    'default_venue_name' => 'Teatro Colón · Sala principal',
    'allowed_hosts' => ['teatrocolon.org.ar'], 'ticket_hosts' => ['teatrocolon.org.ar'],
    'artwork_hosts' => ['teatrocolon.org.ar'],
    'artwork_host_path_prefixes' => ['teatrocolon.org.ar' => '/wp-content/uploads/'],
    'adapter_note' => 'All six official season pages passed a no-write production dry-run with 42 projected '
        .'eligible on-site sessions, no parser errors and unchanged event/source tables. The 2027 season has at most six '
        .'pages of ten production cards. Only its main-hall cards with a matching first-party poster and '
        .'detail URL are read. A detail must corroborate the Teatro Colón name, Tucumán 1171 entrance, '
        .'2027 season, printed date and clock, matching mobile date text, and first-party OG artwork. '
        .'The venue itself identifies Tucumán 1171 as a theatre entrance. Other halls, undated, '
        .'offsite, cancelled and incomplete sessions are held. At most eighteen four-detail batches.',
];

$config['sources']['esplanade-huayi-2027-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-25T14:25:00Z',
    'name' => 'Esplanade official Huayi 2027 programme',
    'url' => \App\Services\EventSources\EsplanadeHuayiCalendar::URL,
    'format' => 'esplanade-huayi-public',
    'default_timezone' => 'Asia/Singapore', 'default_country_code' => 'SG',
    'default_city' => 'Singapore', 'default_venue_name' => 'Esplanade – Theatres on the Bay',
    'allowed_hosts' => ['www.esplanade.com'], 'ticket_hosts' => ['www.esplanade.com'],
    'artwork_hosts' => ['edge.sitecorecloud.io'],
    'artwork_host_path_prefixes' => ['edge.sitecorecloud.io' => '/theesplanad5789-esplanade9e9b-prod2dbd-27bc/media/project/esplanade/images/whats-on/festival-and-series/2027/huayi/events/'],
    'adapter_note' => 'Production no-write preview twice verified sixteen first-party show cards, sixteen details and thirty-five complete timed sessions with artwork. One mismatched workshop is held. The official Huayi 2027 index currently embeds all sixteen first-party show cards despite pagination metadata showing two pages. '
        .'At most four same-host show details are fetched in each rotating refresh. A timed session requires matching '
        .'index/detail title, first start, venue tag, on-site Esplanade room, exact start and end, visible local clock '
        .'and the same first-party event image. Partial, off-site, all-day and changed-publisher records are held. '
        .'The official publisher address is 1 Esplanade Drive, Singapore 038981. No ticket URL is inferred.',
];

$config['sources']['venue-q110249102-c144d2a9'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2027-01-01T23:30:00Z',
    'name' => 'Haus Beda official calendar',
    'url' => \App\Services\EventSources\HausBedaCalendar::URL,
    'format' => 'haus-beda-public',
    'default_timezone' => 'Europe/Berlin', 'default_country_code' => 'DE',
    'default_city' => 'Bitburg', 'default_venue_name' => 'Haus Beda',
    'default_venue_address' => 'Bedaplatz 1, 54634 Bitburg',
    'allowed_hosts' => ['www.haus-beda.de'], 'ticket_hosts' => [],
    'artwork_hosts' => ['www.haus-beda.de'],
    'artwork_host_path_prefixes' => ['www.haus-beda.de' => '/wp-content/uploads/'],
    'verified_venue_identity' => [
        'names' => ['hausbeda', 'hausbedabitburg'], 'name' => 'Haus Beda',
        'country_code' => 'DE', 'country_names' => ['de', 'germany'], 'city' => 'Bitburg',
        'latitude' => 49.97125, 'longitude' => 6.52065,
        'verified_address' => ['street' => 'Bedaplatz', 'housenumber' => '1',
            'postcode' => '54634', 'state_code' => 'RP'],
    ],
    'adapter_note' => 'Overrides the same discovered venue key after its one-event iCalendar URL disappeared. '
        .'The current official calendar provides changing per-event iCalendar links. Only a first-party single-date card '
        .'with matching iCalendar UID, title, local date and time, a bounded same-day duration, an on-site room and '
        .'a first-party poster is published. Exhibition spans, inconsistent calendar files and unverified booking links are held. '
        .'The independent venue address proof remains Bedaplatz 1, 54634 Bitburg.',
];

$config['sources']['venue-q142087640-bdf4bd6d'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2027-01-02T00:02:00Z',
    'name' => 'Cine Moon Jequié official dated screenings',
    'url' => \App\Services\EventSources\CineMoonScreenings::URL,
    'format' => 'cine-moon-public',
    'default_timezone' => 'America/Bahia', 'default_country_code' => 'BR',
    'default_city' => 'Jequié', 'default_venue_name' => 'Cine Moon',
    'default_venue_address' => 'Av. Dep. Luiz Eduardo Magalhães, s/n — Golden Mall',
    'allowed_hosts' => ['cinemooncinemas.com.br'], 'ticket_hosts' => [],
    'artwork_hosts' => ['cinesis.s3.amazonaws.com'],
    'artwork_host_path_prefixes' => ['cinesis.s3.amazonaws.com' => '/movie-theater/movies/'],
    'verified_venue_identity' => [
        'names' => ['cinemoon'], 'name' => 'Cine Moon',
        'country_code' => 'BR', 'country_names' => ['br', 'brazil'], 'city' => 'Jequié',
        'latitude' => -13.8368155, 'longitude' => -40.0745292,
        'verified_address' => ['street' => 'Av. Dep. Luiz Eduardo Magalhães',
            'postcode' => '45204-125', 'state_code' => 'BA'],
    ],
    'adapter_note' => 'Overrides the same venue source key after the homepage stopped carrying ordinary Event JSON-LD. '
        .'The first-party programme date navigation links current and future day pages. Only a future ScreeningEvent '
        .'with a matching listed Movie, session URL, exact Cine Moon Golden Mall Jequié address, local time and '
        .'specific cinema-published poster is eligible. Empty days, mismatched venue or image, and unchecked '
        .'booking destinations are held. At most three dated pages are read per rotating pass.',
];

$config['sources']['venue-q990767-01aac85b'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-30T07:14:17Z',
    'name' => 'Bonner Kinemathek — Kino in der Brotfabrik official screenings',
    'url' => 'https://www.bonnerkinemathek.de/programm/',
    'format' => 'venue-index-jsonld',
    'default_timezone' => 'Europe/Berlin', 'default_country_code' => 'DE',
    'default_city' => 'Bonn',
    'allowed_hosts' => ['www.bonnerkinemathek.de'],
    'ticket_hosts' => ['www.bonnerkinemathek.de'],
    'artwork_hosts' => ['www.bonnerkinemathek.de'],
    'announced_offsets' => true,
    'verified_venue_identity' => [
        'names' => ['brotfabrikbonn', 'bonnerkinemathek', 'kinoinderbrotfabrik'],
        'name' => 'Kino in der Brotfabrik',
        'country_code' => 'DE', 'country_names' => ['de', 'germany', 'deutschland'],
        'city' => 'Bonn', 'latitude' => 50.740949, 'longitude' => 7.123494,
        'document_url' => 'https://www.bonnerkinemathek.de/programm/lieblingsmenschen-die-aussergewoehnliche-freundschaft-von-agnes-und-amir-3/',
        'document_sha256' => '9f6e9f2f6a6b6624964299db8eaeb7a49e1bebdc5931689535acab23d5f5fc05',
    ],
    'adapter_note' => 'The verified venue homepage links the first-party Filme / Tickets programme. '
        .'The programme indexes individual Screening/Event pages with explicit offset timestamps, '
        .'matching Kino in der Brotfabrik address and publisher artwork. The existing same-host '
        .'index and venue-identity checks remain required; this does not add another source.',
];

$config['sources']['gam-santiago-fitam-2027-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-25T14:55:00Z',
    'name' => 'GAM Santiago official Teatro a Mil 2027 programme',
    'url' => \App\Services\EventSources\GamSantiagoCalendar::URL,
    'format' => 'gam-santiago-public',
    'default_timezone' => 'America/Santiago', 'default_country_code' => 'CL',
    'default_city' => 'Santiago', 'default_venue_name' => 'Centro Gabriela Mistral - GAM',
    'allowed_hosts' => ['gam.cl'], 'ticket_hosts' => [], 'artwork_hosts' => ['gam.cl'],
    'artwork_host_path_prefixes' => ['gam.cl' => '/media/images/'],
    'adapter_note' => 'Two production no-write previews each found sixteen complete normalized first performances from 34 official detail pages, with unchanged event/source counts. A card with conflicting 2026/2027 dates and pages lacking timing or venue evidence are held. The official Teatro a Mil 2027 festival index links first-party GAM show pages. '
        .'At most four show details are fetched per rotating pass. A first announced performance needs a matching '
        .'index title and date, the show canonical page, matching official OG/Event artwork, Event data for its start, on-site GAM room and street address, '
        .'a first-party image and a visible duration. Multi-day endDate is treated as the run end, never as a single '
        .'performance duration. Off-site, untimed and incomplete shows are held. No ticket URL is inferred.',
];

$config['sources']['melkweg-amsterdam-official'] = [
    'enabled' => false, 'fetch_enabled' => false, 'official' => true, 'auto_publish' => false,
    'verified_at' => '2026-12-25',
    'name' => 'Melkweg Amsterdam official agenda',
    'url' => \App\Services\EventSources\MelkwegAmsterdamCalendar::URL,
    'format' => 'melkweg-amsterdam-public',
    'default_timezone' => 'Europe/Amsterdam', 'default_country_code' => 'NL',
    'default_city' => 'Amsterdam', 'default_venue_name' => 'Melkweg',
    'allowed_hosts' => ['www.melkweg.nl'], 'ticket_hosts' => [],
    'artwork_hosts' => ['assets.melkweg.nl'],
    'artwork_host_path_prefixes' => ['assets.melkweg.nl' => '/eventpages/'],
    'adapter_note' => 'The official Melkweg agenda embeds dated events with exact UTC starts, ends, and first-party event artwork. The same-host detail page must match the index title, start and image and name a corroborated Melkweg room. The official visitor and venue pages place MAX, OZ, UP and Cinema at Lijnbaansgracht 234a; ANN/Annie at 238; Expo at Marnixstraat 409. At most eight detail pages are read per rotating pass. Untimed, moved, cancelled, private, off-site, long-running and mismatched items remain held. Disabled pending production no-write review and repeat publication evidence.',
];

$config['sources']['venue-q37927481-7bfaad27'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-29T14:49:00Z',
    'name' => 'Cine Glauber Rocha official session feed',
    'url' => \App\Services\EventSources\CineGlauberRochaCalendar::URL,
    'format' => 'cine-glauber-public',
    'default_timezone' => 'America/Bahia', 'default_country_code' => 'BR',
    'default_city' => 'Salvador', 'default_venue_name' => 'Cine Glauber Rocha',
    'allowed_hosts' => ['www.cineglauberrocha.com.br'],
    'ticket_hosts' => ['cineglauberrocha.tikt.com.br'],
    'artwork_hosts' => ['www.cineglauberrocha.com.br'],
    'artwork_host_path_prefixes' => ['www.cineglauberrocha.com.br' => '/img/cartaz/'],
    'adapter_note' => 'Two no-write production previews projected 112 updates to exact uniquely matched owned screenings and six creates, with zero duplicates or database writes. '
        .'The original venue source key and owned event IDs are retained. The first-party homepage embeds programacao.json; only fresh vendabem sessions with a matching film, '
        .'specific first-party poster, future local showtime, duration, room and exact ticket query are eligible. '
        .'The homepage example mode is explicitly rejected. Booking/time/room conflicts are held instead of copied.',
];

$config['sources']['rockhal-luxembourg-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-29',
    'name' => 'Rockhal official Luxembourg agenda',
    'url' => \App\Services\EventSources\RockhalLuxembourgCalendar::URL,
    'format' => 'rockhal-luxembourg-public',
    'default_timezone' => 'Europe/Luxembourg', 'default_country_code' => 'LU',
    'default_city' => 'Esch-sur-Alzette', 'default_venue_name' => 'Rockhal',
    'allowed_hosts' => ['rockhal.lu'], 'ticket_hosts' => [],
    'artwork_hosts' => ['apps.ticketmatic.com'],
    'artwork_host_path_prefixes' => ['apps.ticketmatic.com' => '/obj/filestore/prod/10491/events/'],
    'adapter_note' => 'Production no-write checks twice matched official Rockhal show dates, venue and event-specific artwork. The official Rockhal agenda links up to 150 first-party show pages. '
        .'At most four same-host details are fetched per rotating pass. Event structured data must have exact local '
        .'start and end, official Rockhal promoter, street and postcode, visible on-site room, and event-specific '
        .'Ticketmatic artwork whose event ID matches its official booking URL. Off-site, untimed, cancelled and '
        .'incomplete shows are held; no external ticket URL is inferred. The venue address is corroborated by the '
        .'official Rockhal visitor page. Repeat publication and refresh remain subject to live verification.',
];

$config['sources']['frida-cinema-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-31T14:12:00Z',
    'name' => 'The Frida Cinema official Santa Ana calendar',
    'url' => \App\Services\EventSources\FridaCinemaCalendar::URL,
    'format' => 'frida-cinema-public',
    'default_timezone' => 'America/Los_Angeles', 'default_country_code' => 'US',
    'default_city' => 'Santa Ana', 'default_venue_name' => 'The Frida Cinema',
    'allowed_hosts' => ['thefridacinema.org'], 'ticket_hosts' => ['thefridacinema.org'],
    'artwork_hosts' => ['s3.amazonaws.com'],
    'artwork_host_path_prefixes' => ['s3.amazonaws.com' => '/nightjarprod/content/uploads/sites/344/'],
    'verified_venue_identity' => [
        'names' => ['fridacinema', 'thefridacinema'], 'name' => 'The Frida Cinema',
        'country_code' => 'US', 'country_names' => ['us', 'unitedstates'],
        'city' => 'Santa Ana', 'latitude' => 33.748084, 'longitude' => -117.864606,
        'venue_address' => '305 E 4th Street, Santa Ana, CA 92701, United States',
        'document_url' => 'https://thefridacinema.org/parking-and-bus-routes/',
        'independent_location_url' => 'https://www.wikidata.org/wiki/Q44881913',
    ],
    'adapter_note' => 'Live no-write production preview validated 200 dated showings with specific posters and official booking links. The venue prints 305 E 4th Street; independently claimed Wikidata coordinates place it in Santa Ana. Only the current and next local months are read, at most 200 future complete showings. Failed identity, missing booking/poster and cancelled items are held.',
];

$config['sources']['filmhaus-saarbruecken-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-31T14:30:00Z',
    'name' => 'Filmhaus Saarbrücken official screening programme',
    'url' => \App\Services\EventSources\FilmhausSaarbrueckenCalendar::URL,
    'format' => 'filmhaus-sb-public',
    'default_timezone' => 'Europe/Berlin', 'default_country_code' => 'DE',
    'default_city' => 'Saarbrücken', 'default_venue_name' => 'Filmhaus Saarbrücken',
    'allowed_hosts' => ['filmhaus-sb.de'], 'ticket_hosts' => ['filmhaus-sb.de'],
    'artwork_hosts' => ['cdn.cineweb.de'],
    'artwork_host_path_prefixes' => ['cdn.cineweb.de' => '/media/'],
    'verified_venue_identity' => [
        'names' => ['filmhaussaarbrücken', 'filmhaussaarbruecken'],
        'name' => 'Filmhaus Saarbrücken', 'country_code' => 'DE',
        'city' => 'Saarbrücken', 'latitude' => 49.23208, 'longitude' => 6.99989,
        'venue_address' => 'Mainzer Straße 8, 66111 Saarbrücken, Germany',
        'document_url' => 'https://filmhaus.saarbruecken.de/service/anfahrt',
        'official_programme_link_url' => 'https://filmhaus.saarbruecken.de/filmhaus',
        'current_address_url' => 'https://filmhaus-sb.de/mehr/anfahrt-kontakt',
        'independent_location_url' => 'https://www.wikidata.org/wiki/Q50843744',
    ],
    'adapter_note' => 'The production no-write preview validated 40 upcoming screenings and 10 specific film images from the first ten first-party film pages, with no normalization failures. The official city Filmhaus pages link to the current programme host and print Mainzer Straße 8; the current host repeats that address. An independent venue record corroborates the Saarbrücken coordinates. Complete future ScreeningEvent rows require a matching first-party film detail and event-specific film image. Only eight film pages are fetched in one bounded pass; verified images are cached briefly and refreshed. Missing images, conflicting titles, untimed and cancelled rows are held.',
];

$config['sources']['cinesala-sao-paulo-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-31T15:00:00Z',
    'name' => 'Cinesala São Paulo official weekly film programme',
    'url' => \App\Services\EventSources\CinesalaProgramme::URL,
    'format' => 'cinesala-programme',
    'default_timezone' => 'America/Sao_Paulo', 'default_country_code' => 'BR',
    'default_city' => 'São Paulo', 'default_venue_name' => 'Cinesala',
    'allowed_hosts' => ['www.cinesala.com.br'], 'ticket_hosts' => ['www.cinesala.com.br'],
    'artwork_hosts' => ['images.squarespace-cdn.com'],
    'artwork_host_path_prefixes' => ['images.squarespace-cdn.com' => '/content/v1/540e5d44e4b03111c0805763/'],
    'verified_venue_identity' => [
        'names' => ['cinesala'], 'name' => 'Cinesala', 'country_code' => 'BR',
        'city' => 'São Paulo', 'latitude' => -23.5636173, 'longitude' => -46.6863586,
        'venue_address' => 'Rua Fradique Coutinho, 361, São Paulo, SP, Brazil',
        'official_address_url' => 'https://www.cinesala.com.br/em-cartaz/',
        'independent_location_url' => 'https://www.wikidata.org/wiki/Q139619788',
    ],
    'adapter_note' => 'Live production no-write preview validated 22 future screenings from four titles with 22 event-specific posters and zero normalization failures. The weekly programme explicitly states a short date window, film times, individual poster blocks and no-screening exceptions. Dated seller links contradict some no-screening exceptions, so the official programme is used as the destination and seller links never supply date evidence.',
];

$config['sources']['reine-blanche-paris-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-31T15:30:00Z',
    'name' => 'Théâtre La Reine Blanche Paris official programme',
    'url' => \App\Services\EventSources\ReineBlancheCalendar::URL,
    'format' => 'reine-blanche-public',
    'default_timezone' => 'Europe/Paris', 'default_country_code' => 'FR',
    'default_city' => 'Paris', 'default_venue_name' => 'Théâtre La Reine Blanche',
    'allowed_hosts' => ['www.reineblanche.com'], 'ticket_hosts' => ['www.reineblanche.com'],
    'artwork_hosts' => ['www.reineblanche.com'],
    'artwork_host_path_prefixes' => ['www.reineblanche.com' => '/thumbs/calendrier/theatre/'],
    'verified_venue_identity' => [
        'names' => ['theatrelareineblanche', 'lareineblanche'],
        'name' => 'Théâtre La Reine Blanche', 'country_code' => 'FR',
        'city' => 'Paris', 'latitude' => 48.8867743, 'longitude' => 2.3589877,
        'venue_address' => '2 bis passage Ruelle, 75018 Paris, France',
        'official_address_url' => 'https://www.reineblanche.com/informations',
        'independent_location_url' => 'https://www.wikidata.org/wiki/Q22666628',
    ],
    'adapter_note' => 'The Paris address is checked afresh on the official information page. The first-party programme links show pages with exact named dates, start times, venue rooms and specific posters. Only the Paris theatre category and named Paris rooms are accepted; unverified Avignon and outside performances stay held. At most eight first-party details are fetched per bounded cycle and complete rows are cached briefly.',
];

$config['sources']['tanglewood-bso-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-31T16:26:00Z',
    'name' => 'Boston Symphony Orchestra Tanglewood official calendar',
    'url' => \App\Services\EventSources\TanglewoodCalendar::URL,
    'format' => 'tanglewood-public',
    'default_timezone' => 'America/New_York', 'default_country_code' => 'US',
    'default_city' => 'Lenox', 'default_venue_name' => 'Tanglewood',
    'allowed_hosts' => ['www.bso.org'], 'ticket_hosts' => ['www.bso.org'],
    'artwork_hosts' => ['cdn.bso.org'],
    'artwork_host_path_prefixes' => ['cdn.bso.org' => '/uploads/'],
    'verified_venue_identity' => [
        'names' => ['tanglewood', 'studioelindecenterformusicandlearning', 'koussevitzkymusicshed'],
        'name' => 'Tanglewood', 'country_code' => 'US', 'city' => 'Lenox',
        'latitude' => 42.349166666667, 'longitude' => -73.31,
        'venue_address' => '297 West Street, Lenox, MA 01240, United States',
        'official_address_url' => 'https://www.bso.org/tanglewood/visit/getting-to-tanglewood',
        'independent_location_url' => 'https://www.wikidata.org/wiki/Q1528686',
    ],
    'adapter_note' => 'The official BSO calendar binds exact dated performance links and card-specific images to named Studio E or Music Shed rooms. Each refresh checks both room addresses on BSO directions, rejects outside rooms, and follows only bounded first-party pagination. The Tanglewood venue and coordinates are independently identified by Wikidata Q1528686.',
];

$config['sources']['venue-q4879140-ea5e73a5'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-31T16:40:00Z',
    'name' => 'Bedford Esquires official event calendar',
    'url' => 'https://www.bedfordesquires.co.uk/events/',
    'format' => 'venue-jsonld-calendar',
    'allowed_hosts' => ['www.bedfordesquires.co.uk'],
    'ticket_hosts' => ['www.bedfordesquires.co.uk'],
    'artwork_hosts' => ['www.bedfordesquires.co.uk'],
    'artwork_host_path_prefixes' => ['www.bedfordesquires.co.uk' => '/wp-content/uploads/'],
    'default_country_code' => 'GB', 'default_city' => 'Bedford',
    'default_timezone' => 'UTC', 'announced_offsets' => true,
    'verified_venue_identity' => [
        'names' => ['bedfordesquires'], 'name' => 'Bedford Esquires',
        'country_code' => 'GB', 'country_names' => ['gb', 'unitedkingdom', 'uk'],
        'city' => 'Bedford', 'latitude' => 52.1391212, 'longitude' => -0.4741602,
        'venue_address' => '60A Bromham Road, Bedford MK40 2QG, United Kingdom',
        'document_url' => 'https://www.bedfordesquires.co.uk/events/',
        'independent_location_url' => 'https://www.wikidata.org/wiki/Q4879140',
    ],
    'adapter_note' => 'The already verified Bedford venue publishes a complete multi-event Event JSON-LD list on its first-party calendar. Import its venue-bound dated rows directly instead of following slow detail pages; unnamed or offsite Place rows remain under review. The official event list and venue address were rechecked on 31 December 2026.',
];

$config['sources']['sub-rooms-stroud-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-31T17:05:00Z',
    'name' => 'The Sub Rooms Stroud official calendar',
    'url' => \App\Services\EventSources\SubRoomsCalendar::URL,
    'format' => 'sub-rooms-public',
    'allowed_hosts' => ['thesubrooms.co.uk'],
    'ticket_hosts' => ['thesubrooms.co.uk'],
    'artwork_hosts' => ['thesubrooms.co.uk'],
    'artwork_host_path_prefixes' => ['thesubrooms.co.uk' => '/media/'],
    'default_country_code' => 'GB', 'default_city' => 'Stroud',
    'default_timezone' => 'Europe/London', 'announced_offsets' => true,
    'default_venue_name' => 'The Sub Rooms',
    'verified_venue_identity' => [
        'names' => ['thesubrooms', 'stroudsubscriptionrooms', 'subscriptionrooms', 'centralbarkitchenthesubrooms'],
        'name' => 'The Sub Rooms', 'country_code' => 'GB', 'city' => 'Stroud',
        'latitude' => 51.744897, 'longitude' => -2.21711,
        'venue_address' => 'George Street, Stroud, Gloucestershire GL5 1AE, United Kingdom',
        'document_url' => 'https://thesubrooms.co.uk/whats-on/',
        'independent_location_url' => 'https://www.wikidata.org/wiki/Q26563403',
    ],
    'adapter_note' => 'The official calendar serves dated and timed cards tagged for The Sub Rooms or its in-building Central Bar & Kitchen, with card-specific artwork. The official footer prints the Stroud postal address and Wikidata Q26563403 independently corroborates the building, coordinates and former site. Undated and untagged cards are held.',
];

$config['sources']['venue-q931449-c0be453a'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-31T17:50:00Z',
    'name' => 'Ryman Auditorium official calendar',
    'url' => 'https://www.ryman.com/calendar',
    'format' => 'venue-jsonld-calendar',
    'allowed_hosts' => ['www.ryman.com'],
    'ticket_hosts' => ['www.ryman.com', 'www.axs.com'],
    'artwork_hosts' => ['images.discovery-prod.axs.com'],
    'default_country_code' => 'US', 'default_city' => 'Nashville',
    'default_timezone' => 'America/Chicago', 'announced_offsets' => true,
    'verified_venue_identity' => [
        'names' => ['rymanauditorium'], 'name' => 'Ryman Auditorium',
        'country_code' => 'US', 'country_names' => ['us', 'unitedstates', 'unitedstatesofamerica'],
        'city' => 'Nashville', 'latitude' => 36.16125, 'longitude' => -86.77850,
        'venue_address' => '116 Rep. John Lewis Way North, Nashville, TN 37219, United States',
        'document_url' => 'https://www.ryman.com/contact',
        'independent_location_url' => 'https://baiku.app/nashville/places/ryman-auditorium/',
    ],
    'adapter_note' => 'The official Ryman calendar embeds dated Event JSON-LD with a complete Nashville street address and event-specific AXS artwork. The official contact page corroborates that address, and an independent OpenStreetMap-based place record corroborates the coordinate. Only exact Ryman Auditorium Place rows are eligible; the separate Opry House is excluded. The prior discovered Ford Lounge page and its UTC venue default were incorrect for this Nashville calendar.',
];

$config['sources']['venue-q604015-28d75d9d'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2026-12-19T10:07:10Z',
    'name' => 'Cow Palace official upcoming events',
    'url' => \App\Services\EventSources\CowPalaceCalendar::URL,
    'format' => 'cow-palace-public',
    'allowed_hosts' => ['www.cowpalace.com'],
    'ticket_hosts' => ['www.cowpalace.com'],
    'artwork_hosts' => ['www.cowpalace.com'],
    'artwork_host_path_prefixes' => ['www.cowpalace.com' => '/wp-content/uploads/'],
    'default_country_code' => 'US', 'default_city' => 'Daly City',
    'default_timezone' => 'America/Los_Angeles', 'announced_offsets' => true,
    'default_venue_name' => 'Cow Palace',
    'verified_venue_identity' => [
        'names' => ['cowpalace', 'californiastatelivestockpavilion', 'cowpalacedalycity'],
        'name' => 'Cow Palace', 'country_code' => 'US',
        'country_names' => ['us', 'unitedstates'], 'city' => 'Daly City',
        'latitude' => 37.706666666667, 'longitude' => -122.41861111111,
        'venue_address' => '2600 Geneva Ave, Daly City, CA 94014, United States',
        'document_url' => \App\Services\EventSources\CowPalaceCalendar::URL,
    ],
    'adapter_note' => 'The prior first-party iCalendar endpoint returned an empty body. The venue-owned upcoming-events page and each exact event detail now corroborate scheduled date, time, event-specific image, venue category and printed Daly City street address. Changed-status, incomplete, off-origin or expired shows are held.',
];

$config['sources']['enzoaccra-venue'] = [
    // The venue page is distinct from the broad Accra ticket index. Activate
    // only after a live refresh confirms the same-card artwork and ICS proof.
    'enabled' => false, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'name' => 'ENZO Accra official venue calendar',
    'url' => 'https://egotickets.com/enzoaccra',
    'format' => 'egotickets-public',
    'allowed_hosts' => ['egotickets.com'],
    'ticket_hosts' => ['egotickets.com'],
    'artwork_hosts' => ['egotickets-core-cdn.s3.eu-north-1.amazonaws.com'],
    'default_timezone' => 'Africa/Accra', 'default_country_code' => 'GH',
    'default_city' => 'Accra', 'default_venue_name' => 'Enzo',
    'adapter_note' => 'The eGotickets ENZO venue profile explicitly links its five current Accra announcements. Only exact Enzo venue rows with a same-card poster, structured date and matching downloadable ICS are accepted. Pending live refresh and duplicate review against the city-wide eGotickets source.',
];

$config['sources']['arena-guadalajara-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2027-01-02T03:00:00Z',
    'name' => 'Arena Guadalajara official calendar',
    'url' => \App\Services\EventSources\ArenaGuadalajaraCalendar::URL,
    'format' => 'arena-guadalajara-public',
    'allowed_hosts' => ['arenaguadalajara.com'],
    'ticket_hosts' => ['www.superboletos.com'],
    'artwork_hosts' => ['admin.arenamonterrey.warelan.com'],
    'artwork_host_path_prefixes' => ['admin.arenamonterrey.warelan.com' => '/uploads/event/'],
    'default_country_code' => 'MX', 'default_city' => 'Guadalajara',
    'default_timezone' => 'America/Mexico_City', 'default_venue_name' => 'Arena Guadalajara',
    'adapter_note' => 'The official Arena Guadalajara cartelera displays its Guadalajara street address and its JS calls the Warelan next_events feed with location=3. Only exact location-3 dated sessions with Superboletos booking URLs pass. HTTP image URLs are upgraded only after the exact HTTPS image is fetched and verified. A bounded terminal pagination page and nonempty future rows are required. Live read-only refresh on 2027-01-02 returned 32 future sessions with tickets and verified artwork.',
];

$config['sources']['suhai-music-hall-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2027-01-02T03:45:00+00:00',
    'name' => 'Suhai Music Hall official programme',
    'url' => 'https://suhaimusichall.com.br/eventos/',
    'format' => 'venue-index-jsonld',
    'default_timezone' => 'America/Sao_Paulo', 'default_country_code' => 'BR',
    'default_city' => 'São Paulo', 'default_venue_name' => 'Suhai Music Hall',
    'allowed_hosts' => ['suhaimusichall.com.br'],
    'ticket_hosts' => ['www.ticketmaster.com.br', 'www.eventim.com.br', 'ingressodigital.com'],
    'artwork_hosts' => ['suhaimusichall.com.br'],
    'artwork_host_path_prefixes' => ['suhaimusichall.com.br' => '/wp-content/uploads/'],
    'verified_venue_identity' => [
        'names' => ['suhaimusichall'], 'name' => 'Suhai Music Hall',
        'country_code' => 'BR', 'country_names' => ['br', 'brazil', 'brasil'],
        'city' => 'São Paulo', 'latitude' => -23.6786344, 'longitude' => -46.6986738,
        'document_url' => 'https://suhaimusichall.com.br/contato/',
    ],
    'adapter_note' => 'The first-party programme links same-host /evento/ detail pages. '
        .'Future Event JSON-LD must bind to the independently documented Suhai venue identity. '
        .'A date-only announcement keeps its time unconfirmed; booking and artwork use only vetted hosts. '
        .'Offsite, cancelled and incomplete announcements remain under review.',
];

$config['sources']['etihad-arena-abu-dhabi'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2027-01-02T04:00:00+00:00',
    'name' => 'Etihad Arena official events',
    'url' => \App\Services\EventSources\EtihadArenaCalendar::URL,
    'format' => 'etihad-arena-public',
    'default_timezone' => 'Asia/Dubai', 'default_country_code' => 'AE',
    'default_city' => 'Abu Dhabi', 'default_venue_name' => 'Etihad Arena',
    'allowed_hosts' => ['www.etihadarena.ae'],
    'ticket_hosts' => ['www.etihadarena.ae'],
    'artwork_hosts' => ['media.myconnect.ae'],
    'artwork_host_path_prefixes' => ['media.myconnect.ae' => '/-/media/yasconnect/project/ya/events-'],
    'adapter_note' => 'The official event index and each same-origin detail must agree on title, single date, '
        .'Etihad Arena address and a future performance time. Conflicting or multi-day cards are held. '
        .'The publisher image path is restricted to its own event collection.',
];

$config['sources']['grandwest-cape-town-official'] = [
    'enabled' => true, 'fetch_enabled' => true, 'official' => true, 'auto_publish' => true,
    'verified_at' => '2027-01-02T04:00:00+00:00',
    'name' => 'GrandWest Cape Town official events',
    'url' => \App\Services\EventSources\GrandWestCalendar::URL,
    'format' => 'grandwest-public',
    'default_timezone' => 'Africa/Johannesburg', 'default_country_code' => 'ZA',
    'default_city' => 'Cape Town', 'default_venue_name' => 'GrandWest',
    'allowed_hosts' => ['www.suninternational.com'],
    'ticket_hosts' => ['itickets.co.za', 'blubloodtickets.com', 'www.bigconcerts.co.za',
        'www.webtickets.co.za', 'www.ticketmaster.co.za'],
    'artwork_hosts' => ['media.suninternational.com'],
    'adapter_note' => 'The first-party GrandWest index displays event cards corroborated by its embedded event data. '
        .'Only future single-date cards with matching event-specific artwork and an approved booking link publish. '
        .'Multi-day, cancelled, postponed or conflicting rows are held for review.',
];

return $config;
