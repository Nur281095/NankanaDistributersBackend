<?php

declare(strict_types=1);

namespace App\Support\Delivery;

use InvalidArgumentException;

/**
 * Candidate (DRAFT) delivery-zone geometry for Nankana Distributors.
 *
 * STATUS: research output, NOT approved coverage. Nothing in this class may be
 * written to delivery_zones.geometry or used to activate a zone. It exists so
 * that sourced candidate polygons can be loaded into delivery_zones.draft_geometry
 * and reviewed on the admin map by someone who knows the delivery rounds.
 *
 * What is in here
 *  - Every existing zone code, always with status "draft".
 *  - Real polygons only where OpenStreetMap has a mapped settlement footprint
 *    (landuse=residential way) lying on the routed road. Five such polygons were
 *    found; three sit on a route and are included in a draft geometry.
 *  - geometry => null wherever no reliable polygon exists (five of seven zones).
 *  - A candidate settlement list per route built from OpenStreetMap place nodes.
 *    Those are POINTS, not boundaries, and none has been confirmed by the business.
 *
 * What is deliberately NOT in here
 *  - No invented coordinates, buffers, circles, rectangles or bounding boxes.
 *  - No tehsil/district/municipal polygon standing in for a delivery area.
 *
 * Provenance and transcription check
 *  Research date: 2026-12-20. Polygon rings were retrieved from the Nominatim
 *  lookup API (polygon_geojson=1) and carried into this file as text. Each ring was
 *  checked against the source for vertex count (OSM way node list), exact bounding
 *  box, closure and validity. Run `php artisan delivery-zones:verify-candidate-sources`
 *  on a machine with internet access to re-download every way from the OSM API and
 *  compare it coordinate by coordinate before relying on it.
 *
 * Licence
 *  All coordinates, names and IDs here are derived from OpenStreetMap and are
 *  © OpenStreetMap contributors, licensed under the Open Database License 1.0
 *  (https://opendatacommons.org/licenses/odbl/1-0/). Keep this notice with the
 *  file, credit "© OpenStreetMap contributors" wherever a map or list built from
 *  it is shown publicly, and see docs/delivery-zones/NOTICE-OSM.md for the
 *  share-alike note.
 *
 * Coordinate order is GeoJSON: [longitude, latitude], WGS84 decimal degrees.
 */
final class CandidateDeliveryZoneGeometry
{
    public const string DATASET_VERSION = '2026-12-20.1';

    public const string RETRIEVED_AT = '2026-12-20';

    public const string OSM_LICENSE = 'ODbL-1.0 (Open Database License 1.0)';

    public const string OSM_ATTRIBUTION = '© OpenStreetMap contributors, ODbL 1.0, https://www.openstreetmap.org/copyright';

    /** The seven zone codes that already exist in delivery_zones. */
    public const array ZONE_CODES = [
        'nankana-city',
        'shahkot-road',
        'manawala-road',
        'mangtawala-road',
        'buchaki',
        'warbuton',
        'mandi-buchyana',
    ];

    /** The only status this class ever reports. */
    public const string STATUS_DRAFT = 'draft';

    public const string REVIEW_BOUNDARY_MISSING = 'boundary_missing';

    public const string REVIEW_PARTIAL = 'partial_boundary_requires_local_review';

    public const string FLAG_SETTLEMENTS_UNCONFIRMED = 'settlements_unconfirmed';

    public const string FLAG_ENDPOINT_UNCONFIRMED = 'endpoint_unconfirmed';

    public const string FLAG_BOUNDARY_MISSING = 'boundary_missing';

    public const string FLAG_BOUNDARY_PARTIAL = 'boundary_partial';

    /**
     * Proximity bands used in the settlement lists. They are an analysis aid,
     * not a business rule: straight-line distance from the OSM place node to the
     * OSRM-routed road centreline. A side-road connection was NOT verified.
     */
    public const array PROXIMITY_BANDS = [
        'endpoint' => 'the route endpoint itself',
        'on_road' => 'place node within 500 m of the routed road',
        'side_road_unverified' => 'place node 500 m to 1.5 km from the routed road; side-road link not verified',
        'nearby_only' => 'place node 1.5 km to 3 km from the routed road; close in straight line only',
        'beyond_endpoint' => 'past the endpoint; excluded unless separately confirmed',
        'adjacent_to_city_unclassified' => 'place node within 3 km of the Nankana Sahib town node; owner must decide whether it belongs to the city zone',
    ];

    /**
     * Settlement footprints mapped in OpenStreetMap as landuse=residential ways.
     * These are built-up-area outlines traced by OSM contributors from imagery.
     * They are NOT official village (mauza/chak) boundaries.
     *
     * Source per polygon: https://www.openstreetmap.org/{key}
     * Retrieved 2026-12-20 through
     * https://nominatim.openstreetmap.org/lookup?osm_ids=W{id}&format=jsonv2&polygon_geojson=1
     */
    private const array POLYGONS = [
        'way/1081678997' => [
            'name' => 'Chak 562 GB Zafarwal',
            'osm_type' => 'way',
            'osm_id' => 1081678997,
            'osm_tags' => 'landuse=residential',
            'osm_version' => 1,
            'osm_changeset' => 124124548,
            'osm_last_edited' => '2022-07-27T07:12:51Z',
            'zone' => 'mandi-buchyana',
            'included_in_draft' => true,
            'distance_to_routed_road_m' => 236,
            'positions' => 22,
            // Exterior ring, [longitude, latitude], closed, counter-clockwise, unsimplified.
            'ring' => [
                [73.6345598, 31.4316556], [73.6350378, 31.4309956], [73.6349505, 31.4307465], [73.6347207, 31.4306486],
                [73.6359059, 31.4289065], [73.637508, 31.4298641], [73.6378041, 31.4294896], [73.6403404, 31.4310143],
                [73.6408636, 31.4303824], [73.6414226, 31.4306871], [73.6402877, 31.4321499], [73.6409459, 31.4325443],
                [73.6401536, 31.4336137], [73.6392378, 31.4330665], [73.638819, 31.4335864], [73.639245, 31.4338238],
                [73.6388292, 31.4343082], [73.63843, 31.4340433], [73.6380604, 31.4345209], [73.6377116, 31.4342998],
                [73.6380922, 31.4338131], [73.6345598, 31.4316556],
            ],
        ],
        'way/1082210794' => [
            'name' => 'Chak 586 GB Selwan',
            'osm_type' => 'way',
            'osm_id' => 1082210794,
            'osm_tags' => 'landuse=residential',
            'osm_version' => 1,
            'osm_changeset' => 124207659,
            'osm_last_edited' => '2022-07-29T00:37:01Z',
            'zone' => 'mandi-buchyana',
            'included_in_draft' => true,
            'distance_to_routed_road_m' => 0,
            'positions' => 8,
            // Exterior ring, [longitude, latitude], closed, counter-clockwise, unsimplified.
            'ring' => [
                [73.5960547, 31.4269752], [73.5990002, 31.423463], [73.6017897, 31.4251608], [73.6008144, 31.4264425],
                [73.6015249, 31.4303978], [73.5981541, 31.4297667], [73.5989417, 31.4286897], [73.5960547, 31.4269752],
            ],
        ],
        'way/1081930671' => [
            'name' => 'Talwandian',
            'osm_type' => 'way',
            'osm_id' => 1081930671,
            'osm_tags' => 'landuse=residential',
            'osm_version' => 1,
            'osm_changeset' => 124158283,
            'osm_last_edited' => '2022-07-27T21:03:40Z',
            'zone' => 'buchaki',
            'included_in_draft' => true,
            'distance_to_routed_road_m' => 0,
            'positions' => 12,
            // Exterior ring, [longitude, latitude], closed, counter-clockwise, unsimplified.
            'ring' => [
                [73.6786957, 31.394415], [73.6797783, 31.394107], [73.6803245, 31.3940987], [73.6804318, 31.3944483],
                [73.6813194, 31.3938905], [73.681871, 31.3969776], [73.6805391, 31.3967961], [73.6803733, 31.3962716],
                [73.6794662, 31.3957305], [73.6794175, 31.3952892], [73.6787055, 31.395131], [73.6786957, 31.394415],
            ],
        ],
        'way/1081930676' => [
            'name' => 'Panshanianwala',
            'osm_type' => 'way',
            'osm_id' => 1081930676,
            'osm_tags' => 'landuse=residential',
            'osm_version' => 2,
            'osm_changeset' => 148524378,
            'osm_last_edited' => '2024-03-11T21:52:00Z',
            'zone' => 'buchaki',
            'included_in_draft' => false,
            'distance_to_routed_road_m' => 1045,
            'positions' => 7,
            // Exterior ring, [longitude, latitude], closed, counter-clockwise, unsimplified.
            'ring' => [
                [73.6612885, 31.3736264], [73.6633864, 31.3712312], [73.6668354, 31.3732282], [73.6663661, 31.3736989],
                [73.6658211, 31.3733805], [73.6642943, 31.3753228], [73.6612885, 31.3736264],
            ],
        ],
        'way/1327236723' => [
            'name' => 'Baghoore',
            'osm_type' => 'way',
            'osm_id' => 1327236723,
            'osm_tags' => 'landuse=residential',
            'osm_version' => 1,
            'osm_changeset' => 158211017,
            'osm_last_edited' => '2024-10-22T13:06:27Z',
            'zone' => 'manawala-road',
            'included_in_draft' => false,
            'distance_to_routed_road_m' => 717,
            'positions' => 32,
            // Exterior ring, [longitude, latitude], closed, counter-clockwise, unsimplified.
            'ring' => [
                [73.7166588, 31.5173852], [73.7175614, 31.5162831], [73.7188135, 31.5147512], [73.7193421, 31.5150493],
                [73.7195779, 31.5148829], [73.7200901, 31.515181], [73.7196836, 31.5156939], [73.721448, 31.5167337],
                [73.7206349, 31.5176833], [73.7201877, 31.5173783], [73.7198055, 31.5178843], [73.7201877, 31.5181962],
                [73.7199844, 31.5184319], [73.7210821, 31.519125], [73.7209439, 31.5193399], [73.721635, 31.5197419],
                [73.7215699, 31.5197973], [73.7221798, 31.5201439], [73.7223099, 31.5200122], [73.7229197, 31.5203934],
                [73.7205451, 31.523295], [73.7176366, 31.5216141], [73.7176752, 31.5215024], [73.7182606, 31.520844],
                [73.7182363, 31.5205667], [73.7172118, 31.5199845], [73.7176346, 31.5194577], [73.7171061, 31.5191597],
                [73.7175695, 31.5185081], [73.7177077, 31.5185843], [73.718033, 31.5182239], [73.7166588, 31.5173852],
            ],
        ],
    ];

    /**
     * Candidate settlements per zone, from OpenStreetMap place nodes (Photon
     * reverse search, osm_tag=place, sampled along each OSRM route).
     *
     * Tuple: [name, osm ref, OSM place value, longitude, latitude,
     *         distance along route in km (null for the city),
     *         straight-line offset from the routed road in metres
     *         (for the city: distance from the town node),
     *         proximity band, OSM polygon ref or null].
     *
     * Longitude/latitude here are the position of the OSM place node (a point).
     * They are not boundaries and must never be turned into one.
     */
    private const array SETTLEMENTS = [
        'nankana-city' => [
            ['Dhoot Kot', 'node/12074637469', 'village', 73.693618, 31.4563454, null, 1480, 'adjacent_to_city_unclassified', null],
            ['Kot Hira Das', 'node/9347949842', 'village', 73.7175554, 31.4370196, null, 2136, 'adjacent_to_city_unclassified', null],
            ['Kot Nihal Das', 'node/9347949843', 'village', 73.7234027, 31.4390893, null, 2216, 'adjacent_to_city_unclassified', null],
            ['Dhoop Sari', 'node/9910668847', 'village', 73.6994252, 31.4733213, null, 2242, 'adjacent_to_city_unclassified', null],
            ['Tailan', 'node/9910611435', 'village', 73.7337, 31.4514552, null, 2368, 'adjacent_to_city_unclassified', null],
            ['Khep Wali', 'node/9910668866', 'village', 73.6998703, 31.4799997, null, 2920, 'adjacent_to_city_unclassified', null],
            ['Daria', 'node/9910668846', 'village', 73.7295244, 31.4745959, null, 2924, 'adjacent_to_city_unclassified', null],
        ],
        'shahkot-road' => [
            ['Tailan', 'node/9910611435', 'village', 73.7337, 31.4514552, 0.0, 2325, 'nearby_only', null],
            ['Daria', 'node/9910668846', 'village', 73.7295244, 31.4745959, 0.0, 2894, 'nearby_only', null],
            ['Dera Arain', 'node/11553900974', 'village', 73.7399138, 31.4484668, 0.0, 2970, 'nearby_only', null],
            ['Ahmad da Kot', 'node/11553900975', 'village', 73.739148, 31.4454389, 0.0, 2999, 'nearby_only', null],
            ['Kot Nihal Das', 'node/9347949843', 'village', 73.7234027, 31.4390893, 0.1, 2184, 'nearby_only', null],
            ['Kot Hira Das', 'node/9347949842', 'village', 73.7175554, 31.4370196, 0.7, 2009, 'nearby_only', null],
            ['Kot Hari Singh', 'node/9347949844', 'village', 73.7168044, 31.4283821, 0.7, 2777, 'nearby_only', null],
            ['Shingi Kot', 'node/9913877026', 'village', 73.6811706, 31.4371157, 1.2, 2153, 'nearby_only', null],
            ['Dhoot Kot', 'node/12074637469', 'village', 73.693618, 31.4563454, 2.2, 55, 'on_road', null],
            ['Dhoop Sari', 'node/9910668847', 'village', 73.6994252, 31.4733213, 3.4, 1564, 'nearby_only', null],
            ['Kot Lahab Das', 'node/12074637466', 'village', 73.6776808, 31.465368, 3.9, 641, 'side_road_unverified', null],
            ['Khep Wali', 'node/9910668866', 'village', 73.6998703, 31.4799997, 4.0, 2014, 'nearby_only', null],
            ['Ratoana', 'node/9910668889', 'village', 73.6813521, 31.4726737, 4.3, 115, 'on_road', null],
            ['Kot Bhaga Singh', 'node/9910695943', 'village', 73.6884844, 31.4823074, 4.3, 1376, 'side_road_unverified', null],
            ['Kot Narain Singh', 'node/9910695939', 'village', 73.6906869, 31.4913847, 4.4, 2358, 'nearby_only', null],
            ['Kot Bulaka Singh', 'node/9910695938', 'village', 73.6799503, 31.4948295, 4.8, 2477, 'nearby_only', null],
            ['Kot Ganga Ram', 'node/9910695937', 'village', 73.6778527, 31.490383, 4.9, 1959, 'nearby_only', null],
            ['Kot Mahant', 'node/9910695936', 'village', 73.6681943, 31.4918662, 5.8, 1978, 'nearby_only', null],
            ['Bhattian', 'node/9910696072', 'village', 73.6481923, 31.4602873, 7.2, 1778, 'nearby_only', null],
            ['Shahaliwal', 'node/9910696068', 'village', 73.6474377, 31.4715003, 7.4, 562, 'side_road_unverified', null],
            ['Parray Wali', 'node/9910696066', 'village', 73.6437353, 31.4744338, 7.8, 297, 'on_road', null],
            ['بستی پیڑے والی', 'node/9910696067', 'village', 73.6397338, 31.4781467, 8.3, 49, 'on_road', null],
            ['Chak Wattowan', 'node/9910696064', 'village', 73.6379852, 31.4986807, 10.1, 2101, 'nearby_only', null],
            ['Youngsonabad', 'node/9910696062', 'village', 73.6188113, 31.4825113, 10.6, 237, 'on_road', null],
            ['Martinpur', 'node/9910696073', 'village', 73.60523, 31.4674154, 11.2, 1960, 'nearby_only', null],
            ['CHak 6 GB', 'node/9910696207', 'village', 73.6050202, 31.5002604, 12.7, 688, 'side_road_unverified', null],
            ['Bhagwanpura', 'node/9910844471', 'village', 73.6227686, 31.5145704, 12.7, 2950, 'nearby_only', null],
            ['Sardar Wala', 'node/9910696080', 'village', 73.5790573, 31.4754362, 13.1, 2829, 'nearby_only', null],
            ['Chak 6 GB', 'node/9910844495', 'village', 73.6006297, 31.520434, 14.0, 2215, 'nearby_only', null],
            ['Chak 5 GB', 'node/9910696203', 'village', 73.5852295, 31.5043899, 14.8, 71, 'endpoint', null],
            ['Chak 7 GB', 'node/9910696167', 'village', 73.5766389, 31.514243, 14.8, 1369, 'beyond_endpoint', null],
            ['Chak 8 GB', 'node/9910696155', 'village', 73.5609449, 31.5039334, 14.8, 2367, 'beyond_endpoint', null],
        ],
        'manawala-road' => [
            ['Dhoot Kot', 'node/12074637469', 'village', 73.693618, 31.4563454, 0.0, 1502, 'nearby_only', null],
            ['Kot Hira Das', 'node/9347949842', 'village', 73.7175554, 31.4370196, 0.0, 2116, 'nearby_only', null],
            ['Kot Nihal Das', 'node/9347949843', 'village', 73.7234027, 31.4390893, 0.0, 2186, 'nearby_only', null],
            ['Tailan', 'node/9910611435', 'village', 73.7337, 31.4514552, 0.5, 2047, 'nearby_only', null],
            ['Dera Arain', 'node/11553900974', 'village', 73.7399138, 31.4484668, 0.5, 2717, 'nearby_only', null],
            ['Ahmad da Kot', 'node/11553900975', 'village', 73.739148, 31.4454389, 0.5, 2796, 'nearby_only', null],
            ['Shah Salim Ziarat', 'node/9913633636', 'village', 73.740041, 31.4693173, 1.1, 2599, 'nearby_only', null],
            ['Daria', 'node/9910668846', 'village', 73.7295244, 31.4745959, 1.4, 2011, 'nearby_only', null],
            ['Dhoop Sari', 'node/9910668847', 'village', 73.6994252, 31.4733213, 2.9, 419, 'on_road', null],
            ['Kot Lahab Das', 'node/12074637466', 'village', 73.6776808, 31.465368, 3.4, 2619, 'nearby_only', null],
            ['Khep Wali', 'node/9910668866', 'village', 73.6998703, 31.4799997, 3.5, 38, 'on_road', null],
            ['Ratoana', 'node/9910668889', 'village', 73.6813521, 31.4726737, 3.5, 1898, 'nearby_only', null],
            ['Kot Bhaga Singh', 'node/9910695943', 'village', 73.6884844, 31.4823074, 3.6, 1025, 'side_road_unverified', null],
            ['Kot Ganga Ram', 'node/9910695937', 'village', 73.6778527, 31.490383, 3.7, 2256, 'nearby_only', null],
            ['Kot Narain Singh', 'node/9910695939', 'village', 73.6906869, 31.4913847, 4.5, 1182, 'side_road_unverified', null],
            ['Dhere da Wara', 'node/9910695944', 'village', 73.7118403, 31.4868497, 4.6, 887, 'side_road_unverified', null],
            ['Kot Bulaka Singh', 'node/9910695938', 'village', 73.6799503, 31.4948295, 4.6, 2268, 'nearby_only', null],
            ['Matullah', 'node/9910695978', 'village', 73.7172461, 31.4983625, 5.8, 1049, 'side_road_unverified', null],
            ['Umer Kot', 'node/9910696045', 'village', 73.6864539, 31.508082, 6.5, 1976, 'nearby_only', null],
            ['Bhago Wali', 'node/9910696044', 'village', 73.6974258, 31.5106842, 6.9, 984, 'side_road_unverified', null],
            ['Baghoore', 'node/9910696016', 'village', 73.7199288, 31.5205819, 7.7, 1126, 'side_road_unverified', 'way/1327236723'],
            ['Bagod East', 'node/9910696017', 'village', 73.7028299, 31.5221813, 8.6, 132, 'on_road', null],
            ['Wara Gabian', 'node/9910696055', 'village', 73.6769689, 31.5164273, 9.4, 2548, 'nearby_only', null],
            ['Bagga ka Chak No 2 GB', 'node/9910696056', 'village', 73.6759211, 31.5236714, 10.0, 2189, 'nearby_only', null],
            ['Mehmoodpura', 'node/9913441634', 'village', 73.7078534, 31.5429169, 10.6, 1416, 'side_road_unverified', null],
            ['Chandar Kot', 'node/9910844507', 'village', 73.6892682, 31.538561, 10.7, 409, 'on_road', null],
            ['Kot Nounihal Singh', 'node/12074637073', 'village', 73.6697046, 31.5495988, 11.5, 2228, 'nearby_only', null],
            ['Ahmad Nagar', 'node/12074637074', 'village', 73.6690217, 31.5561636, 12.1, 2448, 'nearby_only', null],
            ['Kotwar', 'node/9913441584', 'village', 73.6919683, 31.5623546, 13.2, 442, 'on_road', null],
            ['Wara Bahlolian', 'node/9913441661', 'village', 73.7045762, 31.5644957, 13.7, 687, 'side_road_unverified', null],
            ['Kairan', 'node/9913441608', 'village', 73.7008729, 31.5677086, 13.9, 273, 'on_road', null],
            ['Wara Dhanolian', 'node/9913441662', 'village', 73.7200013, 31.5776147, 16.3, 497, 'on_road', null],
            ['Ker Wara', 'node/9913441676', 'village', 73.7252774, 31.5761215, 16.5, 922, 'side_road_unverified', null],
            ['Kachi Kothi', 'node/9913441704', 'village', 73.738162, 31.5809768, 16.5, 1798, 'nearby_only', null],
            ['Wara Imam Din Sharqi', 'node/9913441840', 'village', 73.7376606, 31.5890043, 16.5, 1876, 'nearby_only', null],
            ['Ratoola Tibba', 'node/9913441838', 'hamlet', 73.7354103, 31.6048826, 16.5, 2896, 'nearby_only', null],
            ['Wars Changran', 'node/9913441837', 'village', 73.7277516, 31.6066462, 16.7, 2771, 'nearby_only', null],
            ['Khambianwala', 'node/9913441730', 'village', 73.7140999, 31.5903583, 17.3, 628, 'side_road_unverified', null],
            ['Hathianwala', 'node/9913441769', 'village', 73.71386, 31.6074825, 18.1, 2398, 'nearby_only', null],
            ['Kot Rasool', 'node/9913441768', 'village', 73.7061537, 31.5946115, 18.2, 801, 'side_road_unverified', null],
            ['Mananwala', 'node/2391466987', 'town', 73.6918369, 31.5912562, 19.3, 30, 'endpoint', null],
            ['Mangu Ka Vara', 'node/9395827515', 'village', 73.6962723, 31.6065929, 19.3, 1720, 'nearby_only', null],
            ['Iqbal Nagar', 'node/9913441520', 'village', 73.6635068, 31.5914588, 19.3, 2699, 'beyond_endpoint', null],
        ],
        'mangtawala-road' => [
            ['Dhoot Kot', 'node/12074637469', 'village', 73.693618, 31.4563454, 0.0, 1502, 'nearby_only', null],
            ['Dhoop Sari', 'node/9910668847', 'village', 73.6994252, 31.4733213, 0.0, 2235, 'nearby_only', null],
            ['Khep Wali', 'node/9910668866', 'village', 73.6998703, 31.4799997, 0.0, 2909, 'nearby_only', null],
            ['Daria', 'node/9910668846', 'village', 73.7295244, 31.4745959, 0.2, 2773, 'nearby_only', null],
            ['Tailan', 'node/9910611435', 'village', 73.7337, 31.4514552, 1.8, 1526, 'nearby_only', null],
            ['Kot Hira Das', 'node/9347949842', 'village', 73.7175554, 31.4370196, 2.2, 648, 'side_road_unverified', null],
            ['Kot Nihal Das', 'node/9347949843', 'village', 73.7234027, 31.4390893, 2.4, 60, 'on_road', null],
            ['Dera Arain', 'node/11553900974', 'village', 73.7399138, 31.4484668, 2.4, 1822, 'nearby_only', null],
            ['Kot Hari Singh', 'node/9347949844', 'village', 73.7168044, 31.4283821, 2.8, 1258, 'side_road_unverified', null],
            ['Ahmad da Kot', 'node/11553900975', 'village', 73.739148, 31.4454389, 3.2, 1544, 'nearby_only', null],
            ['Sangianwala', 'node/11553900973', 'village', 73.7509491, 31.4516843, 3.9, 2736, 'nearby_only', null],
            ['Chhjanwala', 'node/11553900978', 'hamlet', 73.7480688, 31.44088, 4.0, 1612, 'nearby_only', null],
            ['Pedi', 'node/9910611436', 'village', 73.7294662, 31.4130197, 4.5, 1830, 'nearby_only', null],
            ['Kot Rai Ameer Ali Khan.', 'node/9913876938', 'village', 73.7490765, 31.4327985, 4.8, 1005, 'side_road_unverified', null],
            ['Abbian Wala', 'node/9910611456', 'village', 73.7462827, 31.4206207, 5.4, 101, 'on_road', null],
            ['Kot Amir', 'node/9913876912', 'village', 73.7493319, 31.4230559, 5.4, 291, 'on_road', null],
            ['Tiba Waseera', 'node/9913876911', 'village', 73.7580057, 31.4230571, 5.8, 968, 'side_road_unverified', null],
            ['Waseer Pur', 'node/9913876856', 'village', 73.7694005, 31.4281541, 6.0, 2179, 'nearby_only', null],
            ['Mochiwala', 'node/5419801548', 'village', 73.7320949, 31.4016259, 6.4, 2412, 'nearby_only', null],
            ['Kalibair', 'node/5419801573', 'village', 73.7484886, 31.4048859, 6.9, 933, 'side_road_unverified', null],
            ['Dera Rai Akram Kharal', 'node/9913876855', 'village', 73.7891312, 31.4111294, 8.8, 1925, 'nearby_only', null],
            ['Kot Mahantan', 'node/12824949566', 'village', 73.7963162, 31.410374, 9.0, 2449, 'nearby_only', null],
            ['Khiaray Kalan', 'node/9347931099', 'village', 73.7751528, 31.3947506, 9.6, 53, 'on_road', null],
            ['Kotli Lal Bhattian', 'node/9915800831', 'village', 73.7566488, 31.3848929, 10.0, 1976, 'nearby_only', null],
            ['Kirchpur', 'node/9347931100', 'village', 73.7804856, 31.3880732, 10.4, 179, 'on_road', null],
            ['Kot Bhattian', 'node/9347931101', 'village', 73.7874754, 31.3821501, 11.5, 170, 'on_road', null],
            ['Ismail da Thatta', 'node/9915800916', 'village', 73.7622386, 31.3635722, 11.5, 2991, 'nearby_only', null],
            ['Wandala', 'node/9915800796', 'village', 73.7815135, 31.366073, 12.5, 1360, 'side_road_unverified', null],
            ['Bashir Da Kot', 'node/9347931102', 'village', 73.799021, 31.3684249, 13.4, 72, 'on_road', null],
            ['Ahmad Da Kot', 'node/9347931103', 'village', 73.8035984, 31.3654299, 13.9, 116, 'on_road', null],
            ['Chokhian Wala', 'node/9347931104', 'village', 73.8216297, 31.3600356, 15.8, 33, 'on_road', null],
            ['Murtaza', 'node/9917655148', 'village', 73.823772, 31.35324, 16.0, 712, 'side_road_unverified', null],
            ['Burj Bibi', 'node/9917655150', 'village', 73.8287264, 31.3339665, 17.1, 2676, 'nearby_only', null],
            ['Adda Mangtanwala', 'node/6779826885', 'village', 73.8367262, 31.3510336, 17.2, 687, 'side_road_unverified', null],
            ['Shadida Kot', 'node/9917655149', 'village', 73.8333685, 31.3465677, 17.2, 1216, 'side_road_unverified', null],
            ['Saleem Pur Pakka Pardhan', 'node/9915985927', 'village', 73.8368784, 31.3380811, 17.3, 2122, 'nearby_only', null],
            ['Kot Qaim Din', 'node/9917655147', 'village', 73.8671354, 31.3550157, 17.7, 2708, 'nearby_only', null],
            ['Mangtanwala', 'node/6779826986', 'village', 73.8422503, 31.3716622, 19.0, 35, 'endpoint', null],
            ['Mangti', 'node/9917617598', 'village', 73.8602052, 31.3775753, 19.0, 1804, 'beyond_endpoint', null],
        ],
        'buchaki' => [
            ['Dhoop Sari', 'node/9910668847', 'village', 73.6994252, 31.4733213, 0.0, 2235, 'nearby_only', null],
            ['Daria', 'node/9910668846', 'village', 73.7295244, 31.4745959, 0.0, 2894, 'nearby_only', null],
            ['Khep Wali', 'node/9910668866', 'village', 73.6998703, 31.4799997, 0.0, 2909, 'nearby_only', null],
            ['Tailan', 'node/9910611435', 'village', 73.7337, 31.4514552, 0.1, 2291, 'nearby_only', null],
            ['Dera Arain', 'node/11553900974', 'village', 73.7399138, 31.4484668, 0.1, 2934, 'nearby_only', null],
            ['Ahmad da Kot', 'node/11553900975', 'village', 73.739148, 31.4454389, 0.1, 2960, 'nearby_only', null],
            ['Kot Nihal Das', 'node/9347949843', 'village', 73.7234027, 31.4390893, 0.3, 2126, 'nearby_only', null],
            ['Kot Hira Das', 'node/9347949842', 'village', 73.7175554, 31.4370196, 0.9, 1911, 'nearby_only', null],
            ['Dhoot Kot', 'node/12074637469', 'village', 73.693618, 31.4563454, 1.1, 1208, 'side_road_unverified', null],
            ['Kot Lahab Das', 'node/12074637466', 'village', 73.6776808, 31.465368, 1.6, 2905, 'nearby_only', null],
            ['Kot Hari Singh', 'node/9347949844', 'village', 73.7168044, 31.4283821, 2.8, 2348, 'nearby_only', null],
            ['Shingi Kot', 'node/9913877026', 'village', 73.6811706, 31.4371157, 3.0, 1170, 'side_road_unverified', null],
            ['Latan', 'node/9915773683', 'village', 73.6721347, 31.4179961, 5.3, 1285, 'side_road_unverified', null],
            ['Chak 565 GB East', 'node/9915800574', 'village', 73.6552862, 31.4096641, 6.2, 2697, 'nearby_only', null],
            ['Kot Hussain', 'node/9915800563', 'village', 73.6891655, 31.3972766, 7.1, 684, 'side_road_unverified', null],
            ['Talwandian', 'way/1081930671', 'landuse=residential', 73.6805253, 31.3955099, 7.4, 0, 'on_road', 'way/1081930671'],
            ['Chak 571 GB', 'node/9915800538', 'village', 73.6586113, 31.3885284, 8.5, 2057, 'nearby_only', null],
            ['Mundianala', 'node/9915800595', 'village', 73.6650314, 31.3837953, 8.9, 1380, 'side_road_unverified', null],
            ['Bhinder Majra', 'node/14274828713', 'hamlet', 73.6984953, 31.3795738, 8.9, 1836, 'nearby_only', null],
            ['Thatta Essa', 'node/9915800619', 'village', 73.6843842, 31.3783402, 9.3, 526, 'side_road_unverified', null],
            ['Panshanianwala', 'way/1081930676', 'landuse=residential', 73.664165, 31.3733044, 10.1, 1045, 'side_road_unverified', 'way/1081930676'],
            ['Barkhurdar', 'node/9915800670', 'village', 73.6937666, 31.3567645, 11.1, 1758, 'nearby_only', null],
            ['Khoni', 'node/9915800682', 'village', 73.7039945, 31.3580856, 11.1, 2655, 'nearby_only', null],
            ['Ghazi Town', 'node/9936377904', 'village', 73.6690453, 31.3455712, 13.1, 58, 'on_road', null],
            ['Tibba', 'node/9936377909', 'hamlet', 73.6703435, 31.3416545, 13.5, 197, 'on_road', null],
            ['Kot Rehmat', 'node/9936377889', 'village', 73.6666981, 31.3413389, 13.6, 121, 'on_road', null],
            ['Attari Ram Singh', 'node/9936370189', 'village', 73.6607728, 31.3276051, 15.2, 202, 'on_road', null],
            ['Bada', 'node/9936370169', 'village', 73.6524252, 31.3235985, 15.7, 943, 'side_road_unverified', null],
            ['Isranwalla', 'node/9918079908', 'village', 73.668491, 31.2943064, 17.9, 1515, 'nearby_only', null],
            ['Bucheki', 'node/4027045914', 'town', 73.6616575, 31.3075359, 18.1, 58, 'endpoint', null],
            ['Johloke', 'node/9918079906', 'village', 73.6776318, 31.2893947, 18.1, 2463, 'beyond_endpoint', null],
        ],
        'warbuton' => [
            ['Dhoot Kot', 'node/12074637469', 'village', 73.693618, 31.4563454, 0.0, 1502, 'nearby_only', null],
            ['Kot Hira Das', 'node/9347949842', 'village', 73.7175554, 31.4370196, 0.1, 2071, 'nearby_only', null],
            ['Kot Nihal Das', 'node/9347949843', 'village', 73.7234027, 31.4390893, 0.1, 2139, 'nearby_only', null],
            ['Kot Hari Singh', 'node/9347949844', 'village', 73.7168044, 31.4283821, 0.1, 2969, 'nearby_only', null],
            ['Dhoop Sari', 'node/9910668847', 'village', 73.6994252, 31.4733213, 0.6, 2225, 'nearby_only', null],
            ['Khep Wali', 'node/9910668866', 'village', 73.6998703, 31.4799997, 0.7, 2822, 'nearby_only', null],
            ['Tailan', 'node/9910611435', 'village', 73.7337, 31.4514552, 1.9, 1553, 'nearby_only', null],
            ['Dhere da Wara', 'node/9910695944', 'village', 73.7118403, 31.4868497, 1.9, 2885, 'nearby_only', null],
            ['Ahmad da Kot', 'node/11553900975', 'village', 73.739148, 31.4454389, 2.2, 2377, 'nearby_only', null],
            ['Dera Arain', 'node/11553900974', 'village', 73.7399138, 31.4484668, 2.4, 2106, 'nearby_only', null],
            ['Daria', 'node/9910668846', 'village', 73.7295244, 31.4745959, 2.7, 913, 'side_road_unverified', null],
            ['Shah Salim Ziarat', 'node/9913633636', 'village', 73.740041, 31.4693173, 3.4, 21, 'on_road', null],
            ['Sangianwala', 'node/11553900973', 'village', 73.7509491, 31.4516843, 3.5, 2182, 'nearby_only', null],
            ['Chai Siyalan', 'node/9910696012', 'village', 73.7501318, 31.4916765, 4.8, 2104, 'nearby_only', null],
            ['Wakeel Wala', 'node/9910696011', 'village', 73.7492791, 31.494875, 4.8, 2467, 'nearby_only', null],
            ['Ladoana', 'node/12824949527', 'village', 73.7578356, 31.4698547, 5.1, 407, 'on_road', null],
            ['Kot Jiwan', 'node/9913877142', 'village', 73.7656269, 31.4572008, 5.6, 1922, 'nearby_only', null],
            ['Janiwala', 'node/12824949529', 'village', 73.7721336, 31.4605996, 6.2, 1670, 'nearby_only', null],
            ['Khadan Wala', 'node/12824949528', 'village', 73.7732899, 31.4742821, 6.6, 208, 'on_road', null],
            ['Khudiyana', 'node/9913877147', 'village', 73.7849167, 31.4599312, 7.5, 1965, 'nearby_only', null],
            ['Hussein Kot', 'node/9913809070', 'village', 73.7999739, 31.4867145, 9.1, 787, 'side_road_unverified', null],
            ['Buddha', 'node/9913809043', 'village', 73.8006736, 31.4802824, 9.3, 119, 'on_road', null],
            ['Jhangar Hakim Wala', 'node/9913877190', 'village', 73.8070586, 31.4637863, 9.5, 1744, 'nearby_only', null],
            ['Muhammad Wala', 'node/9913809095', 'village', 73.8153818, 31.4781285, 10.5, 515, 'side_road_unverified', null],
            ['Dhairian', 'node/9913825824', 'village', 73.8335308, 31.4669111, 11.2, 2505, 'nearby_only', null],
            ['Kot Kandar', 'node/9913825823', 'village', 73.8326767, 31.4745997, 11.7, 1753, 'nearby_only', null],
            ['Peeri Wala', 'node/9395814604', 'village', 73.8345924, 31.495461, 13.1, 63, 'on_road', null],
            ['Tibbi Karyali', 'node/12824965662', 'village', 73.8421071, 31.4970268, 13.8, 247, 'on_road', null],
            ['Jeslani Mor', 'node/9913959875', 'village', 73.8558422, 31.5085848, 15.6, 69, 'on_road', null],
            ['Kot Diwarli Shah', 'node/9913972573', 'village', 73.8734569, 31.4895014, 15.6, 2765, 'nearby_only', null],
            ['Jaslani Kalan', 'node/9395814603', 'village', 73.8581406, 31.5132584, 15.9, 392, 'on_road', null],
            ['Sonu', 'node/9913959874', 'village', 73.8357707, 31.5237553, 18.2, 635, 'side_road_unverified', null],
            ['Raheem Nagar', 'node/9395814695', 'village', 73.8546609, 31.5413865, 19.0, 1578, 'nearby_only', null],
            ['Bagh Dera', 'node/9913981794', 'village', 73.8600174, 31.5393192, 19.0, 1931, 'nearby_only', null],
            ['Subedar Wala', 'node/9913981807', 'village', 73.858739, 31.5438041, 19.0, 2049, 'nearby_only', null],
            ['Nath Wala', 'node/9395814686', 'village', 73.8628515, 31.535688, 19.0, 2099, 'nearby_only', null],
            ['Warburton', 'node/9395814602', 'town', 73.8327778, 31.5405206, 20.3, 78, 'endpoint', null],
        ],
        'mandi-buchyana' => [
            ['Dhoop Sari', 'node/9910668847', 'village', 73.6994252, 31.4733213, 0.0, 2235, 'nearby_only', null],
            ['Tailan', 'node/9910611435', 'village', 73.7337, 31.4514552, 0.0, 2325, 'nearby_only', null],
            ['Daria', 'node/9910668846', 'village', 73.7295244, 31.4745959, 0.0, 2894, 'nearby_only', null],
            ['Khep Wali', 'node/9910668866', 'village', 73.6998703, 31.4799997, 0.0, 2909, 'nearby_only', null],
            ['Dera Arain', 'node/11553900974', 'village', 73.7399138, 31.4484668, 0.0, 2970, 'nearby_only', null],
            ['Ahmad da Kot', 'node/11553900975', 'village', 73.739148, 31.4454389, 0.0, 2999, 'nearby_only', null],
            ['Kot Nihal Das', 'node/9347949843', 'village', 73.7234027, 31.4390893, 0.1, 2184, 'nearby_only', null],
            ['Kot Hira Das', 'node/9347949842', 'village', 73.7175554, 31.4370196, 0.7, 2009, 'nearby_only', null],
            ['Kot Hari Singh', 'node/9347949844', 'village', 73.7168044, 31.4283821, 0.7, 2777, 'nearby_only', null],
            ['Dhoot Kot', 'node/12074637469', 'village', 73.693618, 31.4563454, 1.6, 923, 'side_road_unverified', null],
            ['Ratoana', 'node/9910668889', 'village', 73.6813521, 31.4726737, 2.3, 2942, 'nearby_only', null],
            ['Kot Lahab Das', 'node/12074637466', 'village', 73.6776808, 31.465368, 2.8, 2243, 'nearby_only', null],
            ['Shingi Kot', 'node/9913877026', 'village', 73.6811706, 31.4371157, 3.2, 885, 'side_road_unverified', null],
            ['Kot Sadhu Ram', 'node/9913877047', 'village', 73.6595385, 31.4434556, 4.9, 507, 'side_road_unverified', null],
            ['Latan', 'node/9915773683', 'village', 73.6721347, 31.4179961, 5.1, 2542, 'nearby_only', null],
            ['Kot Dayal Das', 'node/9913877062', 'village', 73.657294, 31.4398643, 5.5, 120, 'on_road', null],
            ['Bhattian', 'node/9910696072', 'village', 73.6481923, 31.4602873, 6.1, 2307, 'nearby_only', null],
            ['Zafarwal', 'node/9913877117', 'village', 73.6382391, 31.4317981, 7.4, 539, 'side_road_unverified', 'way/1081678997'],
            ['چک 563 گ ب شرقی', 'node/9915773690', 'village', 73.6335166, 31.41597, 8.2, 2211, 'nearby_only', null],
            ['Selwan', 'node/9918092262', 'village', 73.5989027, 31.4270418, 11.2, 310, 'on_road', 'way/1082210794'],
            ['Khichian dian Jhuggian', 'node/9918092239', 'village', 73.5803516, 31.4229802, 13.0, 374, 'on_road', null],
            ['Lona', 'node/9918092238', 'village', 73.5722757, 31.411194, 14.1, 1407, 'side_road_unverified', null],
            ['Haripur', 'node/9936421362', 'village', 73.5634377, 31.4037697, 14.4, 2120, 'nearby_only', null],
            ['Gangapur', 'node/9910696082', 'village', 73.5649129, 31.4503242, 14.7, 2823, 'nearby_only', null],
            ['Kot Sardaran', 'node/9918096576', 'village', 73.532048, 31.4084843, 15.3, 2976, 'nearby_only', null],
            ['Mandi Buchyana', 'node/4418945889', 'village', 73.557496, 31.4242434, 15.4, 5, 'endpoint', null],
            ['Buchyana', 'node/9910696086', 'village', 73.5494872, 31.4347587, 15.4, 1398, 'beyond_endpoint', null],
        ],
    ];

    /**
     * All seven zones keyed by the existing zone code.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        $retrieved = self::RETRIEVED_AT;

        return [
            'nankana-city' => self::zone(
                code: 'nankana-city',
                name: 'Nankana Sahib City',
                endpoint: null,
                reviewState: self::REVIEW_BOUNDARY_MISSING,
                flags: [self::FLAG_BOUNDARY_MISSING, self::FLAG_SETTLEMENTS_UNCONFIRMED],
                polygonRefs: [],
                route: null,
                sources: [
                    [
                        'name' => 'OpenStreetMap place node "Nankana Sahib" (place=town). A point, not a boundary.',
                        'url' => 'https://www.openstreetmap.org/node/2667308200',
                        'feature_id' => 'node/2667308200',
                        'retrieved_at' => $retrieved,
                        'license' => self::OSM_LICENSE,
                    ],
                    [
                        'name' => 'Government of the Punjab LG&CD, "Municipal Committee Nankana" proposed map (PDF). Not used: could not be downloaded during research, is a map image rather than coordinate data, and belongs to the 2019 demarcation exercise.',
                        'url' => 'https://lgcd.punjab.gov.pk/system/files/Municipal%20Committee%20Nankana.pdf',
                        'feature_id' => null,
                        'retrieved_at' => null,
                        'license' => 'Not stated; treat as all rights reserved until LG&CD confirms',
                    ],
                ],
                limitations: [
                    'No polygon for Nankana Sahib city exists in OpenStreetMap under a searchable name: Nominatim returns only the place=town node, and no named landuse=residential way covers the city.',
                    'The official municipal limit was not obtained. The LG&CD proposed-map PDF timed out on every attempt, and a PDF map would still need georeferencing and digitising by hand.',
                    'A municipal boundary is an administrative limit. It is not the same thing as the area the vans actually cover; the owner must decide the city delivery area either way.',
                    'The tehsil boundary (OSM relation 16090578, geoBoundaries PAK ADM3) covers roughly 30 km by 60 km and must not be used as the city zone.',
                    'Needed: the notified municipal limit as vector data from the Municipal Committee or LG&CD, or a boundary drawn by the delivery team in the admin map editor.',
                ],
            ),

            'shahkot-road' => self::zone(
                code: 'shahkot-road',
                name: 'Shahkot Road',
                endpoint: [
                    'label' => '5 Chak (Chak No. 5 GB)',
                    'osm' => 'node/9910696203',
                    'osm_name' => 'Chak 5 GB',
                    'lon' => 73.5852295,
                    'lat' => 31.5043899,
                    'confidence' => 'medium',
                    'state' => 'identified_needs_local_confirmation',
                    'note' => 'FBR valuation table S.R.O. 356(I)/2022 and OGRA outlet lists place "Chak No. 5/GB" on the main Nankana to Shahkot road in Nankana Sahib tehsil, matching this node 71 m from the routed road. OSM numbering nearby is inconsistent: two different nodes are both named Chak 6 GB. "Chak No. 5/RB Ratian" near Sangla Hill is a different place.',
                ],
                reviewState: self::REVIEW_BOUNDARY_MISSING,
                flags: [self::FLAG_BOUNDARY_MISSING, self::FLAG_SETTLEMENTS_UNCONFIRMED],
                polygonRefs: [],
                route: [
                    'road' => 'Shahkot Road, then Nankana Shahkot Road',
                    'length_km' => 14.8,
                    'source' => 'OSRM demo server driving route Nankana Sahib node to Shahkot node, cut at the point nearest node/9910696203',
                    'url' => 'https://router.project-osrm.org/route/v1/driving/73.7090967,31.4548712;73.4766278,31.5780991?overview=simplified&geometries=geojson&steps=true',
                ],
                sources: [
                    self::osmNodeSource('Chak 5 GB (endpoint, place=village). A point, not a boundary.', 9910696203),
                    self::placeListSource(),
                ],
                limitations: [
                    'No settlement polygon exists in OpenStreetMap within 1.5 km of this road between Nankana Sahib and Chak 5 GB.',
                    'Chak 4 GB Bhagwanpura has an OSM footprint (way/1081307248) but lies about 3 km north of the road, so it was not retrieved or included.',
                    'Endpoint position rests on one OSM contributor plus government documents that name the chak without coordinates.',
                ],
            ),

            'manawala-road' => self::zone(
                code: 'manawala-road',
                name: 'Manawala Road',
                endpoint: [
                    'label' => 'Manawala (OSM: Mananwala)',
                    'osm' => 'node/2391466987',
                    'osm_name' => 'Mananwala',
                    'lon' => 73.6918369,
                    'lat' => 31.5912562,
                    'confidence' => 'medium',
                    'state' => 'identified_needs_local_confirmation',
                    'note' => 'OSM names the road "Manawala-Nankana Sahib Road" and the town "Mananwala" (Sheikhupura District). The road meets the Faisalabad-Sheikhupura-Lahore road about 2.7 km east of the town node, so the last stretch runs on that highway. Unrelated places with similar names exist elsewhere (Manawala in Faisalabad city, Manawan in Lahore).',
                ],
                reviewState: self::REVIEW_BOUNDARY_MISSING,
                flags: [self::FLAG_BOUNDARY_MISSING, self::FLAG_SETTLEMENTS_UNCONFIRMED],
                polygonRefs: [],
                route: [
                    'road' => 'Manawala-Nankana Sahib Road, then Faisalabad-Sheikhupura-Lahore Road',
                    'length_km' => 19.3,
                    'source' => 'OSRM demo server driving route between the two OSM place nodes',
                    'url' => 'https://router.project-osrm.org/route/v1/driving/73.7090967,31.4548712;73.6918369,31.5912562?overview=simplified&geometries=geojson&steps=true',
                ],
                sources: [
                    self::osmNodeSource('Mananwala (endpoint, place=town). A point, not a boundary.', 2391466987),
                    self::osmWaySource('way/1327236723'),
                    self::placeListSource(),
                ],
                limitations: [
                    'Draft geometry is null. The only OSM footprint near this road, Baghoore (way/1327236723), starts 717 m east of the road. It is supplied in candidatePolygons() but not placed in the draft because being near a road is not evidence of service.',
                    'Mananwala town itself has no polygon in OpenStreetMap (place node only).',
                    'Whether deliveries follow the highway west into Mananwala, and which villages on that 2.7 km stretch are served, needs the delivery team.',
                ],
            ),

            'mangtawala-road' => self::zone(
                code: 'mangtawala-road',
                name: 'Mangtawala Road',
                endpoint: [
                    'label' => 'Mangtanwala',
                    'osm' => 'node/6779826986',
                    'osm_name' => 'Mangtanwala',
                    'lon' => 73.8422503,
                    'lat' => 31.3716622,
                    'confidence' => 'low',
                    'state' => self::FLAG_ENDPOINT_UNCONFIRMED,
                    'note' => 'OSM has two candidates: "Mangtanwala" (this node, place=village) and "Adda Mangtanwala" (node/6779826885 at 73.8367262, 31.3510336), about 2.3 km to the south. The Nankana-Mangtanwala Road passes roughly 700 m north of the Adda node before turning north to the village. The business must say which one ends the route.',
                ],
                reviewState: self::REVIEW_BOUNDARY_MISSING,
                flags: [self::FLAG_BOUNDARY_MISSING, self::FLAG_ENDPOINT_UNCONFIRMED, self::FLAG_SETTLEMENTS_UNCONFIRMED],
                polygonRefs: [],
                route: [
                    'road' => 'Nankana-Mangtanwala Road',
                    'length_km' => 19.0,
                    'source' => 'OSRM demo server driving route between the two OSM place nodes',
                    'url' => 'https://router.project-osrm.org/route/v1/driving/73.7090967,31.4548712;73.8422503,31.3716622?overview=simplified&geometries=geojson&steps=true',
                ],
                sources: [
                    self::osmNodeSource('Mangtanwala (candidate endpoint, place=village). A point, not a boundary.', 6779826986),
                    self::osmNodeSource('Adda Mangtanwala (alternative endpoint, place=village). A point, not a boundary.', 6779826885),
                    self::placeListSource(),
                ],
                limitations: [
                    'No settlement polygon exists in OpenStreetMap along this road. The raw OSM extract around Mangtanwala holds a place node and two road lines, nothing else.',
                    'Endpoint identity is unresolved between Mangtanwala village and Adda Mangtanwala.',
                ],
            ),

            'buchaki' => self::zone(
                code: 'buchaki',
                name: 'Buchaki',
                endpoint: [
                    'label' => 'Buchaki (OSM: Bucheki)',
                    'osm' => 'node/4027045914',
                    'osm_name' => 'Bucheki',
                    'lon' => 73.6616575,
                    'lat' => 31.3075359,
                    'confidence' => 'medium',
                    'state' => 'identified_needs_local_confirmation',
                    'note' => 'OSM names the road from Nankana Sahib "Buchey Ki Road"; it reaches the Jaranwala-Lahore road at Bucheki. This is a different place from Mandi Buchyana, which lies 15 km west of Nankana Sahib. Sources disagree on district: Nominatim files the node under Jaranwala Tehsil, Faisalabad, while the FBR valuation table S.R.O. 356(I)/2022 lists Bucheki under Nankana Sahib tehsil. That points to imprecise OSM administrative lines here.',
                ],
                reviewState: self::REVIEW_PARTIAL,
                flags: [self::FLAG_BOUNDARY_PARTIAL, self::FLAG_SETTLEMENTS_UNCONFIRMED],
                polygonRefs: ['way/1081930671'],
                route: [
                    'road' => 'Buchey Ki Road, then Jaranwala Lahore Road',
                    'length_km' => 18.1,
                    'source' => 'OSRM demo server driving route between the two OSM place nodes',
                    'url' => 'https://router.project-osrm.org/route/v1/driving/73.7090967,31.4548712;73.6616575,31.3075359?overview=simplified&geometries=geojson&steps=true',
                ],
                sources: [
                    self::osmWaySource('way/1081930671'),
                    self::osmWaySource('way/1081930676'),
                    self::osmNodeSource('Bucheki (endpoint, place=town). A point, not a boundary.', 4027045914),
                    self::placeListSource(),
                ],
                limitations: [
                    'PARTIAL: the draft geometry holds one settlement footprint (Talwandian, about 6 ha) out of at least 13 candidate settlements within 1.5 km of the road. Activating it as it stands would exclude almost every customer on this route, including Bucheki town.',
                    'Bucheki town itself has no polygon in OpenStreetMap (place node only).',
                    'Panshanianwala (way/1081930676) is supplied in candidatePolygons() but left out of the draft: its footprint starts 1,045 m west of the road.',
                    'The polygon is a built-up-area outline traced in July 2022, not a village boundary; houses built since then, and farmsteads outside the outline, fall outside it.',
                ],
            ),

            'warbuton' => self::zone(
                code: 'warbuton',
                name: 'Warbuton',
                endpoint: [
                    'label' => 'Warbuton (OSM: Warburton)',
                    'osm' => 'node/9395814602',
                    'osm_name' => 'Warburton',
                    'lon' => 73.8327778,
                    'lat' => 31.5405206,
                    'confidence' => 'high',
                    'state' => 'identified_needs_local_confirmation',
                    'note' => 'Single place=town node; OSM spells the road "Nankana-Warbarton Road". Warbuton, Warburton and Warbarton are the same town.',
                ],
                reviewState: self::REVIEW_BOUNDARY_MISSING,
                flags: [self::FLAG_BOUNDARY_MISSING, self::FLAG_SETTLEMENTS_UNCONFIRMED],
                polygonRefs: [],
                route: [
                    'road' => 'Nankana-Warbarton Road',
                    'length_km' => 20.3,
                    'source' => 'OSRM demo server driving route from the Nankana Sahib node to a point just north of Warburton, trimmed where it passes 78 m from the Warburton node',
                    'url' => 'https://router.project-osrm.org/route/v1/driving/73.7090967,31.4548712;73.8330,31.5500?overview=simplified&geometries=geojson&steps=true',
                ],
                sources: [
                    self::osmNodeSource('Warburton (endpoint, place=town). A point, not a boundary.', 9395814602),
                    [
                        'name' => 'Government of the Punjab LG&CD, "Town Committee Warburton" proposed map (PDF). Not used: could not be downloaded during research, is a map image rather than coordinate data, and belongs to the 2019 demarcation exercise.',
                        'url' => 'https://lgcd.punjab.gov.pk/system/files/Town%20Committee%20Warburton.pdf',
                        'feature_id' => null,
                        'retrieved_at' => null,
                        'license' => 'Not stated; treat as all rights reserved until LG&CD confirms',
                    ],
                    self::placeListSource(),
                ],
                limitations: [
                    'No settlement polygon exists in OpenStreetMap along this road or for Warburton town (place nodes only).',
                    'The Town Committee Warburton proposed map could not be retrieved, so no official limit was examined.',
                ],
            ),

            'mandi-buchyana' => self::zone(
                code: 'mandi-buchyana',
                name: 'Mandi Buchyana',
                endpoint: [
                    'label' => 'Mandi Buchyana',
                    'osm' => 'node/4418945889',
                    'osm_name' => 'Mandi Buchyana',
                    'lon' => 73.557496,
                    'lat' => 31.4242434,
                    'confidence' => 'low',
                    'state' => self::FLAG_ENDPOINT_UNCONFIRMED,
                    'note' => 'OSM has three similarly named places: "Mandi Buchyana" (this node, where the road from Nankana Sahib ends), "Buchyana" (node/9910696086, 1.4 km north-west) and "Buchiana" (node/9910696088 with footprint way/1082210285, Chak 19 GB, 4 km further west). The exact name match was used; the business must confirm it. None of them is Bucheki.',
                ],
                reviewState: self::REVIEW_PARTIAL,
                flags: [self::FLAG_BOUNDARY_PARTIAL, self::FLAG_ENDPOINT_UNCONFIRMED, self::FLAG_SETTLEMENTS_UNCONFIRMED],
                polygonRefs: ['way/1081678997', 'way/1082210794'],
                route: [
                    'road' => 'Nankana Sahib Road (OSM name of the Nankana Sahib to Mandi Buchyana road)',
                    'length_km' => 15.4,
                    'source' => 'OSRM demo server driving route between the two OSM place nodes',
                    'url' => 'https://router.project-osrm.org/route/v1/driving/73.7090967,31.4548712;73.5574960,31.4242434?overview=simplified&geometries=geojson&steps=true',
                ],
                sources: [
                    self::osmWaySource('way/1081678997'),
                    self::osmWaySource('way/1082210794'),
                    self::osmNodeSource('Mandi Buchyana (candidate endpoint, place=village). A point, not a boundary.', 4418945889),
                    self::placeListSource(),
                ],
                limitations: [
                    'PARTIAL: the draft geometry holds two settlement footprints (Chak 562 GB Zafarwal and Chak 586 GB Selwan) out of at least 8 candidate settlements within 1.5 km of the road. Activating it as it stands would exclude most customers on this route, including Mandi Buchyana itself.',
                    'Mandi Buchyana has no polygon in OpenStreetMap (place node only).',
                    'Endpoint identity is unresolved between Mandi Buchyana, Buchyana and Buchiana.',
                    'The polygons are built-up-area outlines traced in July 2022, not chak boundaries; newer houses and outlying farmsteads fall outside them.',
                ],
            ),
        ];
    }

    /**
     * @return list<string>
     */
    public static function codes(): array
    {
        return self::ZONE_CODES;
    }

    /**
     * @return array<string, mixed>
     */
    public static function get(string $code): array
    {
        $zones = self::all();

        if (! isset($zones[$code])) {
            throw new InvalidArgumentException("Unknown delivery zone code [{$code}].");
        }

        return $zones[$code];
    }

    /**
     * Draft GeoJSON MultiPolygon for a zone, or null when no sourced polygon exists.
     *
     * @return array{type: string, coordinates: list<list<list<list<float>>>>}|null
     */
    public static function geometryFor(string $code): ?array
    {
        return self::get($code)['geometry'];
    }

    /**
     * Zones that carry a sourced draft geometry. Every one of them is still
     * unconfirmed by the business.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function withGeometry(): array
    {
        return array_filter(self::all(), static fn (array $zone): bool => $zone['geometry'] !== null);
    }

    /**
     * Every OSM footprint retrieved, including those left out of a draft.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function candidatePolygons(): array
    {
        return self::POLYGONS;
    }

    /**
     * Stable fingerprint of a zone's draft geometry, used by the importer to
     * recognise its own earlier import. Null when the zone has no geometry.
     */
    public static function fingerprint(string $code): ?string
    {
        $geometry = self::geometryFor($code);

        return $geometry === null ? null : self::fingerprintOf($geometry);
    }

    /**
     * @param  array<string, mixed>  $geometry
     */
    public static function fingerprintOf(array $geometry): string
    {
        $rings = [];

        foreach ($geometry['coordinates'] ?? [] as $polygon) {
            foreach ($polygon as $ring) {
                $rings[] = implode(';', array_map(
                    static fn (array $position): string => sprintf('%.7F,%.7F', $position[0], $position[1]),
                    $ring,
                ));
            }
        }

        return hash('sha256', ($geometry['type'] ?? '').'|'.implode('|', $rings));
    }

    /**
     * Total number of positions in a geometry (GeometryValidator allows 1,000).
     *
     * @param  array<string, mixed>|null  $geometry
     */
    public static function positionCount(?array $geometry): int
    {
        $count = 0;

        foreach ($geometry['coordinates'] ?? [] as $polygon) {
            foreach ($polygon as $ring) {
                $count += count($ring);
            }
        }

        return $count;
    }

    /**
     * @param  array<string, mixed>|null  $endpoint
     * @param  list<string>  $flags
     * @param  list<string>  $polygonRefs
     * @param  array<string, mixed>|null  $route
     * @param  list<array<string, mixed>>  $sources
     * @param  list<string>  $limitations
     * @return array<string, mixed>
     */
    private static function zone(
        string $code,
        string $name,
        ?array $endpoint,
        string $reviewState,
        array $flags,
        array $polygonRefs,
        ?array $route,
        array $sources,
        array $limitations,
    ): array {
        return [
            'code' => $code,
            'name' => $name,
            'endpoint' => $endpoint,
            'status' => self::STATUS_DRAFT,
            'review_state' => $reviewState,
            'flags' => $flags,
            'geometry' => self::multiPolygon($polygonRefs),
            'geometry_coverage' => $polygonRefs === [] ? 'none' : 'partial',
            'route' => $route,
            'sources' => $sources,
            'settlements' => self::settlements($code),
            'limitations' => $limitations,
            'dataset_version' => self::DATASET_VERSION,
            'attribution' => self::OSM_ATTRIBUTION,
        ];
    }

    /**
     * @param  list<string>  $polygonRefs
     * @return array{type: string, coordinates: list<list<list<list<float>>>>}|null
     */
    private static function multiPolygon(array $polygonRefs): ?array
    {
        if ($polygonRefs === []) {
            return null;
        }

        $coordinates = [];

        foreach ($polygonRefs as $ref) {
            // One polygon per settlement footprint, exterior ring only (the
            // source ways have no holes).
            $coordinates[] = [self::POLYGONS[$ref]['ring']];
        }

        return ['type' => 'MultiPolygon', 'coordinates' => $coordinates];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function settlements(string $code): array
    {
        return array_map(static function (array $row): array {
            [$name, $osm, $place, $lon, $lat, $routeKm, $offsetM, $proximity, $polygonRef] = $row;

            return [
                'name' => $name,
                'osm' => $osm,
                'osm_place' => $place,
                'point' => ['lon' => $lon, 'lat' => $lat],
                'route_km' => $routeKm,
                'offset_m' => $offsetM,
                'proximity' => $proximity,
                'confirmation' => 'unconfirmed',
                'boundary_status' => $polygonRef === null ? 'boundary_missing' : 'osm_landuse_residential_polygon',
                'boundary_source' => $polygonRef === null ? null : 'https://www.openstreetmap.org/'.$polygonRef,
                'included_in_geometry' => $polygonRef !== null && self::POLYGONS[$polygonRef]['included_in_draft'],
            ];
        }, self::SETTLEMENTS[$code]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function osmWaySource(string $ref): array
    {
        $polygon = self::POLYGONS[$ref];

        return [
            'name' => sprintf(
                'OpenStreetMap way "%s" (landuse=residential, version %d, changeset %d, last edited %s). Built-up-area outline, not an official boundary.%s',
                $polygon['name'],
                $polygon['osm_version'],
                $polygon['osm_changeset'],
                $polygon['osm_last_edited'],
                $polygon['included_in_draft'] ? '' : ' Supplied but not included in the draft geometry.',
            ),
            'url' => 'https://www.openstreetmap.org/'.$ref,
            'feature_id' => $ref,
            'retrieved_at' => self::RETRIEVED_AT,
            'license' => self::OSM_LICENSE,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function osmNodeSource(string $name, int $nodeId): array
    {
        return [
            'name' => 'OpenStreetMap node: '.$name,
            'url' => 'https://www.openstreetmap.org/node/'.$nodeId,
            'feature_id' => 'node/'.$nodeId,
            'retrieved_at' => self::RETRIEVED_AT,
            'license' => self::OSM_LICENSE,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function placeListSource(): array
    {
        return [
            'name' => 'Candidate settlement points: OpenStreetMap place nodes listed through the Photon reverse geocoder (osm_tag=place), sampled along the OSRM route. Individual node IDs are in each settlement entry.',
            'url' => 'https://photon.komoot.io/reverse',
            'feature_id' => null,
            'retrieved_at' => self::RETRIEVED_AT,
            'license' => self::OSM_LICENSE,
        ];
    }
}
