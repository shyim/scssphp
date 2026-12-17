<?php

/**
 * SCSSPHP
 *
 * @copyright 2012-2020 Leaf Corcoran
 *
 * @license http://opensource.org/licenses/MIT MIT
 *
 * @link http://scssphp.github.io/scssphp
 */

namespace Shyim\ScssPhp\Compiler;

use Shyim\ScssPhp\Type;

/**
 * The color spaces of CSS Color 4 and the conversions between them.
 *
 * A color is `[Type::T_COLOR, $channel0, $channel1, $channel2, $alpha]` with
 * the name of its space under the key `space`. Without that key the space is
 * `rgb`, and without the fifth element the color is opaque: this is how the
 * parser writes the colors of a stylesheet. A channel which is `null` is a
 * missing channel, written `none`.
 *
 * The conversions, the matrices and the gamut mapping are the ones of Dart
 * Sass (`lib/src/value/color`), which is copyright Google Inc. and under the
 * MIT license.
 *
 * @internal
 */
final class ColorSpaces
{
    /**
     * The channels of each color space: the name, the lower and upper bounds
     * (null for a hue), whether a number must be a percentage, whether the
     * channel is clamped at its lower and its upper bound when a color is
     * created, and the unit it is conventionally written with.
     *
     * @var array<string, list<array{string, float|int|null, float|int|null, bool, bool, bool, string|null}>>
     */
    public const CHANNELS = [
        'rgb' => [
            ['red', 0, 255, false, true, true, null],
            ['green', 0, 255, false, true, true, null],
            ['blue', 0, 255, false, true, true, null],
        ],
        'hsl' => [
            ['hue', null, null, false, false, false, 'deg'],
            ['saturation', 0, 100, true, true, false, '%'],
            ['lightness', 0, 100, true, false, false, '%'],
        ],
        'hwb' => [
            ['hue', null, null, false, false, false, 'deg'],
            ['whiteness', 0, 100, true, false, false, '%'],
            ['blackness', 0, 100, true, false, false, '%'],
        ],
        'srgb' => self::RGB_CHANNELS,
        'srgb-linear' => self::RGB_CHANNELS,
        'display-p3' => self::RGB_CHANNELS,
        'display-p3-linear' => self::RGB_CHANNELS,
        'a98-rgb' => self::RGB_CHANNELS,
        'prophoto-rgb' => self::RGB_CHANNELS,
        'rec2020' => self::RGB_CHANNELS,
        'xyz' => self::XYZ_CHANNELS,
        'xyz-d50' => self::XYZ_CHANNELS,
        'lab' => [
            ['lightness', 0, 100, false, true, true, '%'],
            ['a', -125, 125, false, false, false, null],
            ['b', -125, 125, false, false, false, null],
        ],
        'lch' => [
            ['lightness', 0, 100, false, true, true, '%'],
            ['chroma', 0, 150, false, true, false, null],
            ['hue', null, null, false, false, false, 'deg'],
        ],
        'oklab' => [
            ['lightness', 0, 1, false, true, true, '%'],
            ['a', -0.4, 0.4, false, false, false, null],
            ['b', -0.4, 0.4, false, false, false, null],
        ],
        'oklch' => [
            ['lightness', 0, 1, false, true, true, '%'],
            ['chroma', 0, 0.4, false, true, false, null],
            ['hue', null, null, false, false, false, 'deg'],
        ],
    ];

    private const RGB_CHANNELS = [
        ['red', 0, 1, false, false, false, null],
        ['green', 0, 1, false, false, false, null],
        ['blue', 0, 1, false, false, false, null],
    ];

    private const XYZ_CHANNELS = [
        ['x', 0, 1, false, false, false, null],
        ['y', 0, 1, false, false, false, null],
        ['z', 0, 1, false, false, false, null],
    ];

    /**
     * The alpha channel, described like the channels of a space
     */
    public const ALPHA_CHANNEL = ['alpha', 0, 1, false, false, false, null];

    private const BOUNDED = [
        'rgb' => true, 'hsl' => true, 'hwb' => true, 'srgb' => true, 'srgb-linear' => true,
        'display-p3' => true, 'display-p3-linear' => true, 'a98-rgb' => true, 'prophoto-rgb' => true,
        'rec2020' => true,
    ];

    private const POLAR = ['hsl' => true, 'hwb' => true, 'lch' => true, 'oklch' => true];

    /**
     * The spaces with the same primaries: the matrices are between these
     */
    private const FAMILIES = [
        'rgb' => 'srgb', 'srgb' => 'srgb', 'srgb-linear' => 'srgb',
        'display-p3' => 'p3', 'display-p3-linear' => 'p3',
        'a98-rgb' => 'a98', 'prophoto-rgb' => 'prophoto', 'rec2020' => 'rec2020',
        'xyz' => 'xyz', 'xyz-d50' => 'xyz-d50', 'lms' => 'lms',
    ];

    private const D50 = [0.3457 / 0.3585, 1.0, (1.0 - 0.3457 - 0.3585) / 0.3585];

    private const LAB_KAPPA = 24389 / 27;

    private const LAB_EPSILON = 216 / 24389;

    private const LMS_TO_OKLAB = [
        0.21045426830931400, 0.79361777470230540, -0.00407204301161930,
        1.97799853243116840, -2.42859224204858000, 0.45059370961741100,
        0.02590404246554780, 0.78277171245752960, -0.80867575492307740,
    ];

    private const OKLAB_TO_LMS = [
        1.00000000000000020, 0.39633777737617490, 0.21580375730991360,
        0.99999999999999980, -0.10556134581565854, -0.06385417282581334,
        0.99999999999999990, -0.08948417752981180, -1.29148554801940940,
    ];

    /**
     * The matrices between the linear forms of the families of spaces
     */
    private const MATRICES = [
        'srgb>p3' => [
            0.82246196871436230, 0.17753803128563775, 0.00000000000000000,
            0.03319419885096161, 0.96680580114903840, 0.00000000000000000,
            0.01708263072112003, 0.07239744066396346, 0.91051992861491650,
        ],
        'srgb>a98' => [
            0.71512560685562470, 0.28487439314437535, 0.00000000000000000,
            0.00000000000000000, 1.00000000000000000, 0.00000000000000000,
            0.00000000000000000, 0.04116194845011846, 0.95883805154988160,
        ],
        'srgb>prophoto' => [
            0.52927697762261160, 0.33015450197849283, 0.14056852039889556,
            0.09836585954044917, 0.87347071290696180, 0.02816342755258900,
            0.01687534092138684, 0.11765941425612084, 0.86546524482249230,
        ],
        'srgb>rec2020' => [
            0.62740389593469900, 0.32928303837788370, 0.04331306568741722,
            0.06909728935823208, 0.91954039507545870, 0.01136231556630917,
            0.01639143887515027, 0.08801330787722575, 0.89559525324762400,
        ],
        'srgb>xyz' => [
            0.41239079926595950, 0.35758433938387796, 0.18048078840183430,
            0.21263900587151036, 0.71516867876775590, 0.07219231536073371,
            0.01933081871559185, 0.11919477979462598, 0.95053215224966060,
        ],
        'srgb>xyz-d50' => [
            0.43606574687426936, 0.38515150959015960, 0.14307841996513868,
            0.22249317711056518, 0.71688701309448240, 0.06061980979495235,
            0.01392392146316939, 0.09708132423141015, 0.71409935681588070,
        ],
        'srgb>lms' => [
            0.41222146947076300, 0.53633253726173480, 0.05144599326750220,
            0.21190349581782520, 0.68069955064523420, 0.10739695353694050,
            0.08830245919005641, 0.28171883913612150, 0.62997870167382210,
        ],
        'p3>srgb' => [
            1.22494017628055980, -0.22494017628055996, 0.00000000000000000,
            -0.04205695470968816, 1.04205695470968800, 0.00000000000000000,
            -0.01963755459033443, -0.07863604555063188, 1.09827360014096630,
        ],
        'p3>a98' => [
            0.86400513747404840, 0.13599486252595164, 0.00000000000000000,
            -0.04205695470968816, 1.04205695470968800, 0.00000000000000000,
            -0.02056038078232985, -0.03250613804550798, 1.05306651882783790,
        ],
        'p3>prophoto' => [
            0.63168691934035890, 0.21393038569465722, 0.15438269496498390,
            0.08320371426648458, 0.88586513676302430, 0.03093114897049121,
            -0.00127273456473881, 0.05075510433665735, 0.95051763022808140,
        ],
        'p3>rec2020' => [
            0.75383303436172180, 0.19859736905261630, 0.04756959658566187,
            0.04574384896535833, 0.94177721981169350, 0.01247893122294812,
            -0.00121034035451832, 0.01760171730108989, 0.98360862305342840,
        ],
        'p3>xyz' => [
            0.48657094864821626, 0.26566769316909294, 0.19821728523436250,
            0.22897456406974884, 0.69173852183650620, 0.07928691409374500,
            0.00000000000000000, 0.04511338185890257, 1.04394436890097570,
        ],
        'p3>xyz-d50' => [
            0.51514644296811600, 0.29200998206385770, 0.15713925139759397,
            0.24120032212525520, 0.69222254113138180, 0.06657713674336294,
            -0.00105013914714014, 0.04187827018907460, 0.78427647146852570,
        ],
        'p3>lms' => [
            0.48137985274995443, 0.46211837101131803, 0.05650177623872756,
            0.22883194181124472, 0.65321681938356760, 0.11795123880518774,
            0.08394575232299319, 0.22416527097756642, 0.69188897669944040,
        ],
        'a98>srgb' => [
            1.39835574396077830, -0.39835574396077830, 0.00000000000000000,
            0.00000000000000000, 1.00000000000000000, 0.00000000000000000,
            0.00000000000000000, -0.04292898929447326, 1.04292898929447330,
        ],
        'a98>p3' => [
            1.15009441814101840, -0.15009441814101834, 0.00000000000000000,
            0.04641729862941844, 0.95358270137058150, 0.00000000000000000,
            0.02388759479083904, 0.02650477632633013, 0.94960762888283080,
        ],
        'a98>prophoto' => [
            0.74011750180477920, 0.11327951328898105, 0.14660298490623970,
            0.13755046469802620, 0.83307708026948400, 0.02937245503248977,
            0.02359772990871766, 0.07378347703906656, 0.90261879305221580,
        ],
        'a98>rec2020' => [
            0.87733384166365680, 0.07749370651571998, 0.04517245182062317,
            0.09662259146620378, 0.89152732024418050, 0.01185008828961569,
            0.02292106270284839, 0.04303668501067932, 0.93404225228647230,
        ],
        'a98>xyz' => [
            0.57666904291013080, 0.18555823790654627, 0.18822864623499472,
            0.29734497525053616, 0.62736356625546600, 0.07529145849399789,
            0.02703136138641237, 0.07068885253582714, 0.99133753683763890,
        ],
        'a98>xyz-d50' => [
            0.60977504188618140, 0.20530000261929401, 0.14922063192409227,
            0.31112461220464155, 0.62565323083468560, 0.06322215696067286,
            0.01947059555648168, 0.06087908649415867, 0.74475492045981980,
        ],
        'a98>lms' => [
            0.57643225961839410, 0.36991322261987963, 0.05365451776172635,
            0.29631647054222465, 0.59167613325218850, 0.11200739620558686,
            0.12347825101427760, 0.21949869837199862, 0.65702305061372380,
        ],
        'prophoto>srgb' => [
            2.03438084951699600, -0.72763578993413420, -0.30674505958286180,
            -0.22882573163305037, 1.23174254119010480, -0.00291680955705449,
            -0.00855882878391742, -0.15326670213803720, 1.16182553092195470,
        ],
        'prophoto>p3' => [
            1.63257560870691790, -0.37977161848259840, -0.25280399022431950,
            -0.15370040233755072, 1.16670254724250140, -0.01300214490495082,
            0.01039319529676572, -0.06280731264959440, 1.05241411735282870,
        ],
        'prophoto>a98' => [
            1.38965124815152000, -0.16945907691487766, -0.22019217123664242,
            -0.22882573163305037, 1.23174254119010480, -0.00291680955705449,
            -0.01762544368426068, -0.09625702306122665, 1.11388246674548740,
        ],
        'prophoto>rec2020' => [
            1.20065932951740800, -0.05756805370122346, -0.14309127581618444,
            -0.06994154955888504, 1.08061789759721400, -0.01067634803832895,
            0.00554147334294746, -0.04078219298657951, 1.03524071964363200,
        ],
        'prophoto>xyz' => [
            0.75559074229692100, 0.11271984265940525, 0.08214534209534540,
            0.26832184357857190, 0.71511525666179120, 0.01656289975963685,
            0.00391597276242580, -0.01293344283684181, 1.09807522083429450,
        ],
        'prophoto>xyz-d50' => [
            0.79776664490064230, 0.13518129740053308, 0.03134773412839220,
            0.28807482881940130, 0.71183523424187300, 0.00008993693872564,
            0.00000000000000000, 0.00000000000000000, 0.82510460251046020,
        ],
        'prophoto>lms' => [
            0.71544846056555340, 0.35279155007721186, -0.06824001064276530,
            0.27441164900156710, 0.66779764984123670, 0.05779070115719616,
            0.10978443261622942, 0.18619829115002018, 0.70401727623375040,
        ],
        'rec2020>srgb' => [
            1.66049100210843450, -0.58764113878854950, -0.07284986331988487,
            -0.12455047452159074, 1.13289989712596030, -0.00834942260436947,
            -0.01815076335490530, -0.10057889800800737, 1.11872966136291270,
        ],
        'rec2020>p3' => [
            1.34357825258433200, -0.28217967052613570, -0.06139858205819628,
            -0.06529745278911953, 1.07578791584857460, -0.01049046305945495,
            0.00282178726170095, -0.01959849452449406, 1.01677670726279310,
        ],
        'rec2020>a98' => [
            1.15197839471591630, -0.09750305530240860, -0.05447533941350766,
            -0.12455047452159074, 1.13289989712596030, -0.00834942260436947,
            -0.02253038278105590, -0.04980650742838876, 1.07233689020944460,
        ],
        'rec2020>prophoto' => [
            0.83518733312972350, 0.04886884858605698, 0.11594381828421951,
            0.05403324519953363, 0.92891840856920440, 0.01704834623126199,
            -0.00234203897072539, 0.03633215316169465, 0.96600988580903070,
        ],
        'rec2020>xyz' => [
            0.63695804830129130, 0.14461690358620838, 0.16888097516417205,
            0.26270021201126703, 0.67799807151887100, 0.05930171646986194,
            0.00000000000000000, 0.02807269304908750, 1.06098505771079090,
        ],
        'rec2020>xyz-d50' => [
            0.67351546318827600, 0.16569726370390453, 0.12508294953738705,
            0.27905900514112060, 0.67531800574910980, 0.04562298910976962,
            -0.00193242713400438, 0.02997782679282923, 0.79705920285163550,
        ],
        'rec2020>lms' => [
            0.61675578486544440, 0.36019840122646335, 0.02304581390809228,
            0.26513305939263670, 0.63583937206784910, 0.09902756853951408,
            0.10010262952034828, 0.20390652261661452, 0.69599084786303720,
        ],
        'xyz>srgb' => [
            3.24096994190452130, -1.53738317757009350, -0.49861076029300330,
            -0.96924363628087980, 1.87596750150772060, 0.04155505740717561,
            0.05563007969699360, -0.20397695888897657, 1.05697151424287860,
        ],
        'xyz>p3' => [
            2.49349691194142450, -0.93138361791912360, -0.40271078445071684,
            -0.82948896956157490, 1.76266406031834680, 0.02362468584194359,
            0.03584583024378433, -0.07617238926804170, 0.95688452400768730,
        ],
        'xyz>a98' => [
            2.04158790381074600, -0.56500697427885960, -0.34473135077832950,
            -0.96924363628087980, 1.87596750150772060, 0.04155505740717561,
            0.01344428063203102, -0.11836239223101823, 1.01517499439120540,
        ],
        'xyz>prophoto' => [
            1.40319046337749790, -0.22301514479051668, -0.10160668507413790,
            -0.52623840216330720, 1.48163196292346440, 0.01701879027252688,
            -0.01120226528622150, 0.01824640347962099, 0.91124722749150480,
        ],
        'xyz>rec2020' => [
            1.71665118797126760, -0.35567078377639240, -0.25336628137365980,
            -0.66668435183248900, 1.61648123663493900, 0.01576854581391113,
            0.01763985744531091, -0.04277061325780865, 0.94210312123547400,
        ],
        'xyz>xyz-d50' => [
            1.04792979254499660, 0.02294687060160952, -0.05019226628920519,
            0.02962780877005567, 0.99043442675388000, -0.01707379906341879,
            -0.00924304064620452, 0.01505519149029816, 0.75187428142813700,
        ],
        'xyz>lms' => [
            0.81902243799670300, 0.36190626005289034, -0.12887378152098788,
            0.03298365393238846, 0.92928686158634330, 0.03614466635064235,
            0.04817718935962420, 0.26423953175273080, 0.63354782846943080,
        ],
        'xyz-d50>srgb' => [
            3.13413585290011780, -1.61738599801804200, -0.49066221791109754,
            -0.97879547655577770, 1.91625437739598840, 0.03344287339036693,
            0.07195539255794733, -0.22897675981518200, 1.40538603511311820,
        ],
        'xyz-d50>p3' => [
            2.40393412185549730, -0.99003044249559310, -0.39761363181465614,
            -0.84227001614546880, 1.79895801610670820, 0.01604562477090472,
            0.04819381686413303, -0.09738519815446048, 1.27367136933212730,
        ],
        'xyz-d50>a98' => [
            1.96246703637688060, -0.61074234048150730, -0.34135809808271540,
            -0.97879547655577770, 1.91625437739598840, 0.03344287339036693,
            0.02870443944957101, -0.14067486633170680, 1.34891418141379370,
        ],
        'xyz-d50>prophoto' => [
            1.34578688164715830, -0.25557208737979464, -0.05110186497554526,
            -0.54463070512490190, 1.50824774284514680, 0.02052744743642139,
            0.00000000000000000, 0.00000000000000000, 1.21196754563894520,
        ],
        'xyz-d50>rec2020' => [
            1.64718490467176600, -0.39368189813164710, -0.23595963848828266,
            -0.68266410741738180, 1.64771461274440760, 0.01281708338512084,
            0.02966887665275675, -0.06292589642970030, 1.25355782018657710,
        ],
        'xyz-d50>xyz' => [
            0.95547342148807520, -0.02309845494876452, 0.06325924320057065,
            -0.02836970933386358, 1.00999539808130410, 0.02104144119191730,
            0.01231401486448199, -0.02050764929889898, 1.33036592624212400,
        ],
        'xyz-d50>lms' => [
            0.77070004204311720, 0.34924840261939616, -0.11202351884164681,
            0.00559649248368848, 0.93707234011367690, 0.06972568836252771,
            0.04633714262191069, 0.25277531574310524, 0.85145807674679600,
        ],
        'lms>srgb' => [
            4.07674163607595800, -3.30771153925806200, 0.23096990318210417,
            -1.26843797328503200, 2.60975734928768900, -0.34131937600265710,
            -0.00419607613867551, -0.70341861793593630, 1.70761469407461200,
        ],
        'lms>p3' => [
            3.12776897136187370, -2.25713576259163860, 0.12936679122976494,
            -1.09100901843779790, 2.41333171030692250, -0.32232269186912466,
            -0.02601080193857045, -0.50804133170416700, 1.53405213364273730,
        ],
        'lms>a98' => [
            2.55403683861155660, -1.62197618068286990, 0.06793934207131327,
            -1.26843797328503200, 2.60975734928768900, -0.34131937600265710,
            -0.05623473593749381, -0.56704183956690610, 1.62327657550439990,
        ],
        'lms>prophoto' => [
            1.73835514811572070, -0.98795094275144580, 0.24959579463572504,
            -0.70704940153292660, 1.93437004444013820, -0.22732064290721150,
            -0.08407882206239634, -0.35754060521141334, 1.44161942727380970,
        ],
        'lms>rec2020' => [
            2.13990673043465130, -1.24638949376061800, 0.10648276332596668,
            -0.88473583575776740, 2.16323093836120070, -0.27849510260343340,
            -0.04857374640044396, -0.45450314971409640, 1.50307689611454040,
        ],
        'lms>xyz' => [
            1.22687987584592430, -0.55781499446021710, 0.28139104566596460,
            -0.04057574521480084, 1.11228680328031730, -0.07171105806551635,
            -0.07637293667466007, -0.42149333240224324, 1.58692401983678180,
        ],
        'lms>xyz-d50' => [
            1.28858621817270600, -0.53787174449737450, 0.21358120275423640,
            -0.00253387643187372, 1.09231679887191650, -0.08978292244004273,
            -0.06937382305734124, -0.29500839894431263, 1.18948682451211420,
        ],
    ];

    /**
     * The name of a color space as Sass writes it, or null when it is unknown
     *
     * @param string $name
     *
     * @return string|null
     */
    public static function fromName($name)
    {
        $name = strtolower($name);

        if ($name === 'xyz-d65') {
            return 'xyz';
        }

        return isset(self::CHANNELS[$name]) ? $name : null;
    }

    /**
     * @param string $space
     *
     * @return bool
     */
    public static function isLegacySpace($space)
    {
        return $space === 'rgb' || $space === 'hsl' || $space === 'hwb';
    }

    /**
     * @param string $space
     *
     * @return bool
     */
    public static function isPolarSpace($space)
    {
        return isset(self::POLAR[$space]);
    }

    /**
     * @param string $space
     *
     * @return bool
     */
    public static function isBoundedSpace($space)
    {
        return isset(self::BOUNDED[$space]);
    }

    /**
     * @param array<mixed> $color
     *
     * @return string
     */
    public static function space(array $color)
    {
        return $color['space'] ?? 'rgb';
    }

    /**
     * @param array<mixed> $color
     *
     * @return bool
     */
    public static function isLegacy(array $color)
    {
        return ! isset($color['space']) || $color['space'] === 'hsl' || $color['space'] === 'hwb';
    }

    /**
     * The alpha channel of a color, null when it is missing
     *
     * @param array<mixed> $color
     *
     * @return float|int|null
     */
    public static function alphaOrNull(array $color)
    {
        return \array_key_exists(4, $color) ? $color[4] : 1;
    }

    /**
     * The alpha channel of a color, 0 when it is missing
     *
     * @param array<mixed> $color
     *
     * @return float|int
     */
    public static function alpha(array $color)
    {
        return \array_key_exists(4, $color) ? ($color[4] ?? 0) : 1;
    }

    /**
     * @param array<mixed> $color
     *
     * @return bool
     */
    public static function hasMissingChannel(array $color)
    {
        return $color[1] === null || $color[2] === null || $color[3] === null
            || (\array_key_exists(4, $color) && $color[4] === null);
    }

    /**
     * A color with these very channels
     *
     * @param string         $space
     * @param float|int|null $channel0
     * @param float|int|null $channel1
     * @param float|int|null $channel2
     * @param float|int|null $alpha
     *
     * @return array<mixed>
     */
    public static function raw($space, $channel0, $channel1, $channel2, $alpha = 1)
    {
        if ($alpha !== null && $alpha !== 1) {
            if (self::fuzzyEquals($alpha, 0)) {
                $alpha = 0;
            } elseif (self::fuzzyEquals($alpha, 1)) {
                $alpha = 1;
            }
        }

        $color = [Type::T_COLOR, $channel0, $channel1, $channel2, $alpha];

        if ($space !== 'rgb') {
            $color['space'] = $space;
        }

        return $color;
    }

    /**
     * A color with these channels, normalized as they are when a color is
     * created: a hue is between 0 and 360, a negative saturation or chroma
     * turns the hue around.
     *
     * @param string         $space
     * @param float|int|null $channel0
     * @param float|int|null $channel1
     * @param float|int|null $channel2
     * @param float|int|null $alpha
     *
     * @return array<mixed>
     */
    public static function make($space, $channel0, $channel1, $channel2, $alpha = 1)
    {
        switch ($space) {
            case 'hsl':
                return self::raw(
                    $space,
                    self::normalizeHue($channel0, $channel1 !== null && self::fuzzyLessThan($channel1, 0)),
                    self::normalizeLinear($channel1 === null ? null : abs($channel1)),
                    self::normalizeLinear($channel2),
                    self::normalizeLinear($alpha)
                );

            case 'hwb':
                return self::raw(
                    $space,
                    self::normalizeHue($channel0, false),
                    self::normalizeLinear($channel1),
                    self::normalizeLinear($channel2),
                    self::normalizeLinear($alpha)
                );

            case 'lch':
            case 'oklch':
                return self::raw(
                    $space,
                    self::normalizeLinear($channel0),
                    self::normalizeLinear($channel1 === null ? null : abs($channel1)),
                    self::normalizeHue($channel2, $channel1 !== null && self::fuzzyLessThan($channel1, 0)),
                    self::normalizeLinear($alpha)
                );

            default:
                return self::raw(
                    $space,
                    self::normalizeLinear($channel0),
                    self::normalizeLinear($channel1),
                    self::normalizeLinear($channel2),
                    self::normalizeLinear($alpha)
                );
        }
    }

    /**
     * @param float|int|null $value
     *
     * @return float|int|null
     */
    private static function normalizeLinear($value)
    {
        if ($value === null) {
            return null;
        }

        // a negative zero and NaN are zero
        return $value == 0 || is_nan($value) ? 0 : $value;
    }

    /**
     * @param float|int|null $hue
     * @param bool           $invert
     *
     * @return float|int|null
     */
    private static function normalizeHue($hue, $invert)
    {
        if ($hue === null) {
            return null;
        }

        if ($hue == 0 || ! is_finite($hue)) {
            return 0;
        }

        return self::mod(self::mod($hue, 360) + 360 + ($invert ? 180 : 0), 360);
    }

    /**
     * The remainder of a division, which has the sign of the divisor
     *
     * @param float|int $a
     * @param float|int $b
     *
     * @return float
     */
    public static function mod($a, $b)
    {
        $result = fmod($a, $b);

        if ($result != 0 && ($result < 0) !== ($b < 0)) {
            $result += $b;
        }

        return $result;
    }

    /**
     * @param float|int $a
     * @param float|int $b
     *
     * @return bool
     */
    public static function fuzzyEquals($a, $b)
    {
        if ($a == $b) {
            return true;
        }

        return abs($a - $b) <= 1e-11 && round($a * 1e11) == round($b * 1e11);
    }

    /**
     * @param float|int|null $a
     * @param float|int|null $b
     *
     * @return bool
     */
    public static function fuzzyEqualsNullable($a, $b)
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        return self::fuzzyEquals($a, $b);
    }

    /**
     * @param float|int $a
     * @param float|int $b
     *
     * @return bool
     */
    public static function fuzzyLessThan($a, $b)
    {
        return $a < $b && ! self::fuzzyEquals($a, $b);
    }

    /**
     * @param float|int $a
     * @param float|int $b
     *
     * @return bool
     */
    public static function fuzzyLessThanOrEquals($a, $b)
    {
        return $a < $b || self::fuzzyEquals($a, $b);
    }

    /**
     * @param float|int $a
     * @param float|int $b
     *
     * @return bool
     */
    public static function fuzzyGreaterThanOrEquals($a, $b)
    {
        return $a > $b || self::fuzzyEquals($a, $b);
    }

    /**
     * @param float|int $value
     * @param float|int $min
     * @param float|int $max
     *
     * @return bool
     */
    public static function fuzzyInRange($value, $min, $max)
    {
        return self::fuzzyGreaterThanOrEquals($value, $min) && self::fuzzyLessThanOrEquals($value, $max);
    }

    /**
     * A number between two bounds, as CSS clamps it: NaN is the lower bound
     *
     * @param float|int $value
     * @param float|int $min
     * @param float|int $max
     *
     * @return float|int
     */
    public static function clampLikeCss($value, $min, $max)
    {
        if (is_nan($value)) {
            return $min;
        }

        // the negative zero is below zero
        return $value <= $min ? $min : ($value > $max ? $max : $value);
    }

    /**
     * Whether a channel of a color has no effect on the color: the hue of a
     * gray, for instance
     *
     * @param array<mixed> $color
     * @param int          $index the index of the channel, from 0
     *
     * @return bool
     */
    public static function isChannelPowerless(array $color, $index)
    {
        $space = $color['space'] ?? 'rgb';

        if ($index === 0) {
            if ($space === 'hsl') {
                return self::fuzzyEquals($color[2] ?? 0, 0);
            }

            if ($space === 'hwb') {
                return self::fuzzyGreaterThanOrEquals(($color[2] ?? 0) + ($color[3] ?? 0), 100);
            }

            return false;
        }

        if ($index === 2 && ($space === 'lch' || $space === 'oklch')) {
            return self::fuzzyEquals($color[2] ?? 0, 0);
        }

        return false;
    }

    /**
     * The color in another space
     *
     * @param array<mixed> $color
     * @param string       $space
     * @param bool         $legacyMissing whether a legacy color may get missing channels
     *
     * @return array<mixed>
     */
    public static function toSpace(array $color, $space, $legacyMissing = true)
    {
        $from = $color['space'] ?? 'rgb';

        if ($from === $space) {
            return $color;
        }

        $converted = self::convert($from, $space, $color[1], $color[2], $color[3], self::alpha($color));

        if (! $legacyMissing && self::isLegacySpace($space) && self::hasMissingChannel($converted)) {
            return self::make(
                $space,
                $converted[1] ?? 0,
                $converted[2] ?? 0,
                $converted[3] ?? 0,
                $converted[4] ?? 0
            );
        }

        return $converted;
    }

    /**
     * Converts the channels of a color of a space to another space
     *
     * @param string         $source
     * @param string         $dest
     * @param float|int|null $channel0
     * @param float|int|null $channel1
     * @param float|int|null $channel2
     * @param float|int|null $alpha
     * @param bool           $missingLightness
     * @param bool           $missingChroma
     * @param bool           $missingHue
     * @param bool           $missingA
     * @param bool           $missingB
     *
     * @return array<mixed>
     */
    public static function convert(
        $source,
        $dest,
        $channel0,
        $channel1,
        $channel2,
        $alpha,
        $missingLightness = false,
        $missingChroma = false,
        $missingHue = false,
        $missingA = false,
        $missingB = false
    ) {
        switch ($source) {
            case 'rgb':
                return self::convert(
                    'srgb',
                    $dest,
                    $channel0 === null ? null : $channel0 / 255,
                    $channel1 === null ? null : $channel1 / 255,
                    $channel2 === null ? null : $channel2 / 255,
                    $alpha
                );

            case 'hsl':
                $scaledHue = self::mod(($channel0 ?? 0) / 360, 1);
                $scaledSaturation = ($channel1 ?? 0) / 100;
                $scaledLightness = ($channel2 ?? 0) / 100;

                $m2 = $scaledLightness <= 0.5
                    ? $scaledLightness * ($scaledSaturation + 1)
                    : $scaledLightness + $scaledSaturation - $scaledLightness * $scaledSaturation;
                $m1 = $scaledLightness * 2 - $m2;

                return self::convert(
                    'srgb',
                    $dest,
                    self::hueToRgb($m1, $m2, $scaledHue + 1 / 3),
                    self::hueToRgb($m1, $m2, $scaledHue),
                    self::hueToRgb($m1, $m2, $scaledHue - 1 / 3),
                    $alpha,
                    $channel2 === null,
                    $channel1 === null,
                    $channel0 === null
                );

            case 'hwb':
                if ($channel1 === null && $channel2 === null) {
                    if ($channel0 === null) {
                        return self::make($dest, null, null, null, $alpha);
                    }

                    $converted = self::convert('hwb', $dest, $channel0, 0, 0, $alpha);

                    if ($dest === 'hsl') {
                        return self::make($dest, $converted[1] ?? 0, null, null, $converted[4] ?? 0);
                    }

                    if ($dest === 'lch' || $dest === 'oklch') {
                        return self::make($dest, null, null, $converted[3] ?? 0, $converted[4] ?? 0);
                    }

                    return $converted;
                }

                $scaledHue = self::mod($channel0 ?? 0, 360) / 360;
                $scaledWhiteness = ($channel1 ?? 0) / 100;
                $scaledBlackness = ($channel2 ?? 0) / 100;
                $sum = $scaledWhiteness + $scaledBlackness;

                if ($sum > 1) {
                    $scaledWhiteness /= $sum;
                    $scaledBlackness /= $sum;
                }

                $factor = 1 - $scaledWhiteness - $scaledBlackness;

                return self::convert(
                    'srgb',
                    $dest,
                    self::hueToRgb(0, 1, $scaledHue + 1 / 3) * $factor + $scaledWhiteness,
                    self::hueToRgb(0, 1, $scaledHue) * $factor + $scaledWhiteness,
                    self::hueToRgb(0, 1, $scaledHue - 1 / 3) * $factor + $scaledWhiteness,
                    $alpha,
                    false,
                    false,
                    $channel0 === null
                );

            case 'srgb':
                return self::convertSrgb(
                    $dest,
                    $channel0,
                    $channel1,
                    $channel2,
                    $alpha,
                    $missingLightness,
                    $missingChroma,
                    $missingHue
                );

            case 'srgb-linear':
                if ($dest === 'rgb' || $dest === 'hsl' || $dest === 'hwb' || $dest === 'srgb') {
                    return self::convert(
                        'srgb',
                        $dest,
                        $channel0 === null ? null : self::srgbFromLinear($channel0),
                        $channel1 === null ? null : self::srgbFromLinear($channel1),
                        $channel2 === null ? null : self::srgbFromLinear($channel2),
                        $alpha
                    );
                }

                return self::convertLinear($source, $dest, $channel0, $channel1, $channel2, $alpha);

            case 'display-p3':
                if ($dest === 'display-p3-linear') {
                    return self::make(
                        $dest,
                        $channel0 === null ? null : self::srgbToLinear($channel0),
                        $channel1 === null ? null : self::srgbToLinear($channel1),
                        $channel2 === null ? null : self::srgbToLinear($channel2),
                        $alpha
                    );
                }

                return self::convertLinear($source, $dest, $channel0, $channel1, $channel2, $alpha);

            case 'display-p3-linear':
                if ($dest === 'display-p3') {
                    return self::make(
                        $dest,
                        $channel0 === null ? null : self::srgbFromLinear($channel0),
                        $channel1 === null ? null : self::srgbFromLinear($channel1),
                        $channel2 === null ? null : self::srgbFromLinear($channel2),
                        $alpha
                    );
                }

                return self::convertLinear($source, $dest, $channel0, $channel1, $channel2, $alpha);

            case 'lab':
                return self::convertLab($dest, $channel0, $channel1, $channel2, $alpha, $missingChroma, $missingHue);

            case 'lch':
                $hueRadians = ($channel2 ?? 0) * M_PI / 180;

                return self::convertLab(
                    $dest,
                    $channel0,
                    ($channel1 ?? 0) * cos($hueRadians),
                    ($channel1 ?? 0) * sin($hueRadians),
                    $alpha,
                    $channel1 === null,
                    $channel2 === null
                );

            case 'oklab':
                return self::convertOklab($dest, $channel0, $channel1, $channel2, $alpha, $missingChroma, $missingHue);

            case 'oklch':
                $hueRadians = ($channel2 ?? 0) * M_PI / 180;

                return self::convertOklab(
                    $dest,
                    $channel0,
                    ($channel1 ?? 0) * cos($hueRadians),
                    ($channel1 ?? 0) * sin($hueRadians),
                    $alpha,
                    $channel1 === null,
                    $channel2 === null
                );

            case 'lms':
                return self::convertLms(
                    $dest,
                    $channel0,
                    $channel1,
                    $channel2,
                    $alpha,
                    $missingLightness,
                    $missingChroma,
                    $missingHue,
                    $missingA,
                    $missingB
                );

            case 'xyz-d50':
                return self::convertXyzD50(
                    $dest,
                    $channel0,
                    $channel1,
                    $channel2,
                    $alpha,
                    $missingLightness,
                    $missingChroma,
                    $missingHue,
                    $missingA,
                    $missingB
                );

            default:
                return self::convertLinear($source, $dest, $channel0, $channel1, $channel2, $alpha);
        }
    }

    /**
     * @param string         $dest
     * @param float|int|null $red
     * @param float|int|null $green
     * @param float|int|null $blue
     * @param float|int|null $alpha
     * @param bool           $missingLightness
     * @param bool           $missingChroma
     * @param bool           $missingHue
     *
     * @return array<mixed>
     */
    private static function convertSrgb($dest, $red, $green, $blue, $alpha, $missingLightness, $missingChroma, $missingHue)
    {
        if (($red === null && $green === null && $blue === null) || ($missingLightness && $missingChroma && $missingHue)) {
            return self::make($dest, null, null, null, $alpha);
        }

        switch ($dest) {
            case 'hsl':
            case 'hwb':
                $red = $red ?? 0;
                $green = $green ?? 0;
                $blue = $blue ?? 0;

                if (is_nan($red) || is_nan($green) || is_nan($blue)) {
                    // (PHP ignores NaN where the maximum of Dart is NaN)
                    $max = $min = NAN;
                } else {
                    $max = max($red, $green, $blue);
                    $min = min($red, $green, $blue);
                }
                $delta = $max - $min;

                if ($max == $min) {
                    $hue = 0;
                } elseif ($max == $red) {
                    $hue = 60 * ($green - $blue) / $delta + 360;
                } elseif ($max == $green) {
                    $hue = 60 * ($blue - $red) / $delta + 120;
                } else {
                    $hue = 60 * ($red - $green) / $delta + 240;
                }

                if ($dest === 'hsl') {
                    $lightness = ($min + $max) / 2;
                    $saturation = $lightness == 0 || $lightness == 1
                        ? 0.0
                        : 100 * ($max - $lightness) / min($lightness, 1 - $lightness);

                    if ($saturation < 0) {
                        $hue += 180;
                        $saturation = abs($saturation);
                    }

                    return self::make(
                        $dest,
                        $missingHue || self::fuzzyEquals($saturation, 0) ? null : self::mod($hue, 360),
                        $missingChroma ? null : $saturation,
                        $missingLightness ? null : $lightness * 100,
                        $alpha
                    );
                }

                $whiteness = $min * 100;
                $blackness = 100 - $max * 100;

                return self::make(
                    $dest,
                    $missingHue || self::fuzzyGreaterThanOrEquals($whiteness + $blackness, 100)
                        ? null
                        : self::mod($hue, 360),
                    $missingChroma && $missingLightness ? null : $whiteness,
                    $missingChroma && $missingLightness ? null : $blackness,
                    $alpha
                );

            case 'rgb':
                return self::raw(
                    'rgb',
                    $red === null ? null : $red * 255,
                    $green === null ? null : $green * 255,
                    $blue === null ? null : $blue * 255,
                    $alpha
                );

            case 'srgb-linear':
                return self::make(
                    $dest,
                    $red === null ? null : self::srgbToLinear($red),
                    $green === null ? null : self::srgbToLinear($green),
                    $blue === null ? null : self::srgbToLinear($blue),
                    $alpha
                );

            default:
                return self::convertLinear(
                    'srgb',
                    $dest,
                    $red,
                    $green,
                    $blue,
                    $alpha,
                    $missingLightness,
                    $missingChroma,
                    $missingHue
                );
        }
    }

    /**
     * @param string         $dest
     * @param float|int|null $lightness
     * @param float|int|null $a
     * @param float|int|null $b
     * @param float|int|null $alpha
     * @param bool           $missingChroma
     * @param bool           $missingHue
     *
     * @return array<mixed>
     */
    private static function convertLab($dest, $lightness, $a, $b, $alpha, $missingChroma, $missingHue)
    {
        if ($missingChroma && $missingHue) {
            $a = null;
            $b = null;
        } elseif ($a === null && $b === null) {
            $missingChroma = true;
            $missingHue = true;
        }

        switch ($dest) {
            case 'lab':
                $powerlessAB = $lightness === null || self::fuzzyEquals($lightness, 0);

                return self::raw(
                    'lab',
                    $lightness,
                    $a === null || $powerlessAB ? null : $a,
                    $b === null || $powerlessAB ? null : $b,
                    $alpha
                );

            case 'lch':
                return self::labToLch($dest, $lightness, $a, $b, $alpha);

            default:
                $missingLightness = $lightness === null;
                $lightness = $lightness ?? 0;
                // https://www.w3.org/TR/css-color-4/#lab-to-predefined
                $f1 = ($lightness + 16) / 116;

                return self::convertXyzD50(
                    $dest,
                    self::labFToXorZ(($a ?? 0) / 500 + $f1) * self::D50[0],
                    ($lightness > self::LAB_KAPPA * self::LAB_EPSILON
                        ? $f1 * $f1 * $f1
                        : $lightness / self::LAB_KAPPA) * self::D50[1],
                    self::labFToXorZ($f1 - ($b ?? 0) / 200) * self::D50[2],
                    $alpha,
                    $missingLightness,
                    $missingChroma,
                    $missingHue,
                    $a === null,
                    $b === null
                );
        }
    }

    /**
     * @param float|int $component
     *
     * @return float|int
     */
    private static function labFToXorZ($component)
    {
        // (as Dart cubes: the product, which is not always the closest float to the power)
        $cubed = $component * $component * $component;

        return $cubed > self::LAB_EPSILON ? $cubed : (116 * $component - 16) / self::LAB_KAPPA;
    }

    /**
     * @param string         $dest
     * @param float|int|null $lightness
     * @param float|int|null $a
     * @param float|int|null $b
     * @param float|int|null $alpha
     * @param bool           $missingChroma
     * @param bool           $missingHue
     *
     * @return array<mixed>
     */
    private static function convertOklab($dest, $lightness, $a, $b, $alpha, $missingChroma, $missingHue)
    {
        if ($dest === 'oklch') {
            return self::labToLch($dest, $lightness, $a, $b, $alpha, $missingChroma, $missingHue);
        }

        if ($a === null && $b === null) {
            $missingChroma = true;
            $missingHue = true;
        } elseif ($missingChroma && $missingHue) {
            $a = null;
            $b = null;
        }

        $missingLightness = $lightness === null;
        $missingA = $a === null;
        $missingB = $b === null;
        $lightness = $lightness ?? 0;
        $a = $a ?? 0;
        $b = $b ?? 0;
        $m = self::OKLAB_TO_LMS;

        // https://www.w3.org/TR/css-color-4/#color-conversion-code
        $long = $m[0] * $lightness + $m[1] * $a + $m[2] * $b;
        $medium = $m[3] * $lightness + $m[4] * $a + $m[5] * $b;
        $short = $m[6] * $lightness + $m[7] * $a + $m[8] * $b;

        return self::convertLms(
            $dest,
            $long * $long * $long,
            $medium * $medium * $medium,
            $short * $short * $short,
            $alpha,
            $missingLightness,
            $missingChroma,
            $missingHue,
            $missingA,
            $missingB
        );
    }

    /**
     * @param string         $dest
     * @param float|int|null $long
     * @param float|int|null $medium
     * @param float|int|null $short
     * @param float|int|null $alpha
     * @param bool           $missingLightness
     * @param bool           $missingChroma
     * @param bool           $missingHue
     * @param bool           $missingA
     * @param bool           $missingB
     *
     * @return array<mixed>
     */
    private static function convertLms(
        $dest,
        $long,
        $medium,
        $short,
        $alpha,
        $missingLightness,
        $missingChroma,
        $missingHue,
        $missingA,
        $missingB
    ) {
        if ($missingA && $missingB) {
            $missingChroma = true;
            $missingHue = true;
        } elseif ($missingChroma && $missingHue) {
            $missingA = true;
            $missingB = true;
        }

        if (($missingLightness && $missingChroma && $missingHue) || ($long === null && $medium === null && $short === null)) {
            return self::make($dest, null, null, null, $alpha);
        }

        if ($dest === 'oklab' || $dest === 'oklch') {
            $longScaled = self::cubeRootPreservingSign($long ?? 0);
            $mediumScaled = self::cubeRootPreservingSign($medium ?? 0);
            $shortScaled = self::cubeRootPreservingSign($short ?? 0);
            $m = self::LMS_TO_OKLAB;

            $lightness = $m[0] * $longScaled + $m[1] * $mediumScaled + $m[2] * $shortScaled;
            $a = $m[3] * $longScaled + $m[4] * $mediumScaled + $m[5] * $shortScaled;
            $b = $m[6] * $longScaled + $m[7] * $mediumScaled + $m[8] * $shortScaled;

            if ($dest === 'oklab') {
                return self::raw(
                    'oklab',
                    $missingLightness ? null : $lightness,
                    $missingA ? null : $a,
                    $missingB ? null : $b,
                    $alpha
                );
            }

            return self::labToLch(
                $dest,
                $missingLightness ? null : $lightness,
                $a,
                $b,
                $alpha,
                $missingChroma,
                $missingHue
            );
        }

        return self::convertLinear(
            'lms',
            $dest,
            $long,
            $medium,
            $short,
            $alpha,
            $missingLightness,
            $missingChroma,
            $missingHue,
            $missingA,
            $missingB
        );
    }

    /**
     * @param float|int $number
     *
     * @return float
     */
    private static function cubeRootPreservingSign($number)
    {
        return (abs($number) ** (1 / 3)) * ($number <=> 0);
    }

    /**
     * @param string         $dest
     * @param float|int|null $x
     * @param float|int|null $y
     * @param float|int|null $z
     * @param float|int|null $alpha
     * @param bool           $missingLightness
     * @param bool           $missingChroma
     * @param bool           $missingHue
     * @param bool           $missingA
     * @param bool           $missingB
     *
     * @return array<mixed>
     */
    private static function convertXyzD50(
        $dest,
        $x,
        $y,
        $z,
        $alpha,
        $missingLightness,
        $missingChroma,
        $missingHue,
        $missingA,
        $missingB
    ) {
        if ($missingA && $missingB) {
            $missingChroma = true;
            $missingHue = true;
        } elseif ($missingChroma && $missingHue) {
            $missingA = true;
            $missingB = true;
        }

        if (($missingLightness && $missingChroma && $missingHue) || ($x === null && $y === null && $z === null)) {
            return self::make($dest, null, null, null, $alpha);
        }

        if ($dest === 'lab' || $dest === 'lch') {
            // https://www.w3.org/TR/css-color-4/#color-conversion-code
            $f0 = self::labF(($x ?? 0) / self::D50[0]);
            $f1 = self::labF(($y ?? 0) / self::D50[1]);
            $f2 = self::labF(($z ?? 0) / self::D50[2]);
            $lightness = $missingLightness ? null : (116 * $f1) - 16;
            $a = 500 * ($f0 - $f1);
            $b = 200 * ($f1 - $f2);

            return $dest === 'lab'
                ? self::raw('lab', $lightness, $missingA ? null : $a, $missingB ? null : $b, $alpha)
                : self::labToLch('lch', $lightness, $a, $b, $alpha, $missingChroma, $missingHue);
        }

        return self::convertLinear(
            'xyz-d50',
            $dest,
            $x,
            $y,
            $z,
            $alpha,
            $missingLightness,
            $missingChroma,
            $missingHue,
            $missingA,
            $missingB
        );
    }

    /**
     * @param float|int $component
     *
     * @return float
     */
    private static function labF($component)
    {
        return $component > self::LAB_EPSILON
            ? $component ** (1 / 3)
            : (self::LAB_KAPPA * $component + 16) / 116;
    }

    /**
     * @param string         $dest
     * @param float|int|null $lightness
     * @param float|int|null $a
     * @param float|int|null $b
     * @param float|int|null $alpha
     * @param bool           $missingChroma
     * @param bool           $missingHue
     *
     * @return array<mixed>
     */
    private static function labToLch($dest, $lightness, $a, $b, $alpha, $missingChroma = false, $missingHue = false)
    {
        $missingChroma = $missingChroma || ($a === null && $b === null);
        $missingHue = $missingHue || ($a === null && $b === null);

        // https://www.w3.org/TR/css-color-4/#color-conversion-code
        $chroma = sqrt(($a ?? 0) ** 2 + ($b ?? 0) ** 2);
        $hue = $missingHue || self::fuzzyEquals($chroma, 0) ? null : atan2($b ?? 0, $a ?? 0) * 180 / M_PI;

        return self::make(
            $dest,
            $lightness,
            $missingChroma ? null : $chroma,
            $hue === null || $hue >= 0 ? $hue : $hue + 360,
            $alpha
        );
    }

    /**
     * Converts through the linear form of the spaces, with the matrix between
     * their primaries
     *
     * @param string         $source
     * @param string         $dest
     * @param float|int|null $red
     * @param float|int|null $green
     * @param float|int|null $blue
     * @param float|int|null $alpha
     * @param bool           $missingLightness
     * @param bool           $missingChroma
     * @param bool           $missingHue
     * @param bool           $missingA
     * @param bool           $missingB
     *
     * @return array<mixed>
     */
    private static function convertLinear(
        $source,
        $dest,
        $red,
        $green,
        $blue,
        $alpha,
        $missingLightness = false,
        $missingChroma = false,
        $missingHue = false,
        $missingA = false,
        $missingB = false
    ) {
        if ($missingA && $missingB) {
            $missingChroma = true;
            $missingHue = true;
        } elseif ($missingChroma && $missingHue) {
            $missingA = true;
            $missingB = true;
        }

        if (($missingLightness && $missingChroma && $missingHue) || ($red === null && $green === null && $blue === null)) {
            return self::make($dest, null, null, null, $alpha);
        }

        switch ($dest) {
            case 'hsl':
            case 'hwb':
                $linearDest = 'srgb';
                break;

            case 'lab':
            case 'lch':
                $linearDest = 'xyz-d50';
                break;

            case 'oklab':
            case 'oklch':
                $linearDest = 'lms';
                break;

            default:
                $linearDest = $dest;
        }

        if ($linearDest === $source) {
            $transformedRed = $red;
            $transformedGreen = $green;
            $transformedBlue = $blue;
        } else {
            $linearRed = self::toLinear($source, $red ?? 0);
            $linearGreen = self::toLinear($source, $green ?? 0);
            $linearBlue = self::toLinear($source, $blue ?? 0);
            $key = self::FAMILIES[$source] . '>' . self::FAMILIES[$linearDest];

            if (! isset(self::MATRICES[$key])) {
                throw new \LogicException("No conversion from the color space $source to $dest.");
            }

            $matrix = self::MATRICES[$key];
            $transformedRed = self::fromLinear(
                $linearDest,
                $matrix[0] * $linearRed + $matrix[1] * $linearGreen + $matrix[2] * $linearBlue
            );
            $transformedGreen = self::fromLinear(
                $linearDest,
                $matrix[3] * $linearRed + $matrix[4] * $linearGreen + $matrix[5] * $linearBlue
            );
            $transformedBlue = self::fromLinear(
                $linearDest,
                $matrix[6] * $linearRed + $matrix[7] * $linearGreen + $matrix[8] * $linearBlue
            );
        }

        switch ($dest) {
            case 'hsl':
            case 'hwb':
                return self::convertSrgb(
                    $dest,
                    $transformedRed,
                    $transformedGreen,
                    $transformedBlue,
                    $alpha,
                    $missingLightness,
                    $missingChroma,
                    $missingHue
                );

            case 'lab':
            case 'lch':
                return self::convertXyzD50(
                    $dest,
                    $transformedRed,
                    $transformedGreen,
                    $transformedBlue,
                    $alpha,
                    $missingLightness,
                    $missingChroma,
                    $missingHue,
                    $missingA,
                    $missingB
                );

            case 'oklab':
            case 'oklch':
                return self::convertLms(
                    $dest,
                    $transformedRed,
                    $transformedGreen,
                    $transformedBlue,
                    $alpha,
                    $missingLightness,
                    $missingChroma,
                    $missingHue,
                    $missingA,
                    $missingB
                );

            default:
                return self::make(
                    $dest,
                    $red === null ? null : $transformedRed,
                    $green === null ? null : $transformedGreen,
                    $blue === null ? null : $transformedBlue,
                    $alpha
                );
        }
    }

    /**
     * A channel of a space without its transfer function
     *
     * @param string    $space
     * @param float|int $channel
     *
     * @return float|int
     */
    private static function toLinear($space, $channel)
    {
        switch ($space) {
            case 'srgb':
            case 'display-p3':
                return self::srgbToLinear($channel);

            case 'rgb':
                return self::srgbToLinear($channel / 255);

            case 'a98-rgb':
                return ($channel <=> 0) * (abs($channel) ** (563 / 256));

            case 'prophoto-rgb':
                $abs = abs($channel);

                return $abs <= 16 / 512 ? $channel / 16 : ($channel <=> 0) * ($abs ** 1.8);

            case 'rec2020':
                return ($channel <=> 0) * (abs($channel) ** 2.40);

            default:
                return $channel;
        }
    }

    /**
     * A linear channel with the transfer function of a space
     *
     * @param string    $space
     * @param float|int $channel
     *
     * @return float|int
     */
    private static function fromLinear($space, $channel)
    {
        switch ($space) {
            case 'srgb':
            case 'display-p3':
                return self::srgbFromLinear($channel);

            case 'rgb':
                return self::srgbFromLinear($channel) * 255;

            case 'a98-rgb':
                return ($channel <=> 0) * (abs($channel) ** (256 / 563));

            case 'prophoto-rgb':
                $abs = abs($channel);

                return $abs >= 1 / 512 ? ($channel <=> 0) * ($abs ** (1 / 1.8)) : 16 * $channel;

            case 'rec2020':
                return ($channel <=> 0) * (abs($channel) ** (1 / 2.40));

            default:
                return $channel;
        }
    }

    /**
     * @param float|int $channel
     *
     * @return float
     */
    private static function srgbToLinear($channel)
    {
        // https://www.w3.org/TR/css-color-4/#color-conversion-code
        $abs = abs($channel);

        return $abs <= 0.04045 ? $channel / 12.92 : ($channel <=> 0) * ((($abs + 0.055) / 1.055) ** 2.4);
    }

    /**
     * @param float|int $channel
     *
     * @return float
     */
    private static function srgbFromLinear($channel)
    {
        // https://www.w3.org/TR/css-color-4/#color-conversion-code
        $abs = abs($channel);

        return $abs <= 0.0031308 ? $channel * 12.92 : ($channel <=> 0) * (1.055 * ($abs ** (1 / 2.4)) - 0.055);
    }

    /**
     * @param float|int $m1
     * @param float|int $m2
     * @param float|int $hue
     *
     * @return float|int
     */
    private static function hueToRgb($m1, $m2, $hue)
    {
        if ($hue < 0) {
            $hue += 1;
        }

        if ($hue > 1) {
            $hue -= 1;
        }

        if ($hue < 1 / 6) {
            return $m1 + ($m2 - $m1) * $hue * 6;
        }

        if ($hue < 1 / 2) {
            return $m2;
        }

        if ($hue < 2 / 3) {
            return $m1 + ($m2 - $m1) * (2 / 3 - $hue) * 6;
        }

        return $m1;
    }

    /**
     * Whether the channels of a color are within the bounds of its space
     *
     * @param array<mixed> $color
     *
     * @return bool
     */
    public static function isInGamut(array $color)
    {
        $space = $color['space'] ?? 'rgb';

        if (! isset(self::BOUNDED[$space])) {
            return true;
        }

        foreach (self::CHANNELS[$space] as $i => $channel) {
            if ($channel[1] === null) {
                continue;
            }

            $value = $color[$i + 1] ?? 0;

            if (! self::fuzzyLessThanOrEquals($value, $channel[2]) || ! self::fuzzyGreaterThanOrEquals($value, $channel[1])) {
                return false;
            }
        }

        return true;
    }

    /**
     * The color brought within the bounds of its space
     *
     * @param array<mixed> $color
     * @param string       $method `clip` or `local-minde`
     *
     * @return array<mixed>
     */
    public static function toGamut(array $color, $method)
    {
        if (self::isInGamut($color)) {
            return $color;
        }

        return $method === 'clip' ? self::clip($color) : self::localMinde($color);
    }

    /**
     * @param array<mixed> $color
     *
     * @return array<mixed>
     */
    private static function clip(array $color)
    {
        $space = $color['space'] ?? 'rgb';
        $channels = [];

        foreach (self::CHANNELS[$space] as $i => $channel) {
            $value = $color[$i + 1];
            $channels[] = $value === null || $channel[1] === null
                ? $value
                : self::clampLikeCss($value, $channel[1], $channel[2]);
        }

        return self::make($space, $channels[0], $channels[1], $channels[2], self::alphaOrNull($color));
    }

    /**
     * The gamut mapping of CSS Color 4, which reduces the chroma in Oklch
     * until the color is close enough to a color of the space
     *
     * @param array<mixed> $color
     *
     * @return array<mixed>
     */
    private static function localMinde(array $color)
    {
        // a just noticeable difference between two colors in Oklch
        $jnd = 0.02;
        $epsilon = 0.0001;

        $space = $color['space'] ?? 'rgb';
        $originOklch = self::toSpace($color, 'oklch');
        $lightness = $originOklch[1];
        $hue = $originOklch[3];
        $alpha = self::alphaOrNull($originOklch);

        if (self::fuzzyGreaterThanOrEquals($lightness ?? 0, 1)) {
            return self::isLegacySpace($space)
                ? self::toSpace(self::raw('rgb', 255, 255, 255, self::alphaOrNull($color)), $space)
                : self::make($space, 1, 1, 1, self::alphaOrNull($color));
        }

        if (self::fuzzyLessThanOrEquals($lightness ?? 0, 0)) {
            return self::toSpace(self::raw('rgb', 0, 0, 0, self::alphaOrNull($color)), $space);
        }

        $clipped = self::clip($color);

        if (self::deltaEOK($clipped, $color) < $jnd) {
            return $clipped;
        }

        $min = 0.0;
        $max = $originOklch[2] ?? 0;
        $minInGamut = true;

        while ($max - $min > $epsilon) {
            $chroma = ($min + $max) / 2;

            // The channels are converted without creating an Oklch color first: the
            // conversion is all that is needed.
            $current = self::convert('oklch', $space, $lightness, $chroma, $hue, $alpha);

            if ($minInGamut && self::isInGamut($current)) {
                $min = $chroma;
                continue;
            }

            $clipped = self::isInGamut($current) ? $current : self::clip($current);
            $e = self::deltaEOK($clipped, $current);

            if ($e < $jnd) {
                if ($jnd - $e < $epsilon) {
                    return $clipped;
                }

                $minInGamut = false;
                $min = $chroma;
            } else {
                $max = $chroma;
            }
        }

        return $clipped;
    }

    /**
     * The distance between two colors in Oklab
     *
     * @param array<mixed> $color1
     * @param array<mixed> $color2
     *
     * @return float
     */
    private static function deltaEOK(array $color1, array $color2)
    {
        $lab1 = self::toSpace($color1, 'oklab');
        $lab2 = self::toSpace($color2, 'oklab');

        return sqrt(
            (($lab1[1] ?? 0) - ($lab2[1] ?? 0)) ** 2
            + (($lab1[2] ?? 0) - ($lab2[2] ?? 0)) ** 2
            + (($lab1[3] ?? 0) - ($lab2[3] ?? 0)) ** 2
        );
    }

    /**
     * A color between two colors
     *
     * @param array<mixed> $color1
     * @param array<mixed> $color2
     * @param string       $space         the space the colors are mixed in
     * @param string|null  $hueMethod     `shorter`, `longer`, `increasing` or `decreasing`, for a polar space
     * @param float|int    $weight        how much of the first color, from 0 to 1
     * @param bool         $legacyMissing
     *
     * @return array<mixed>
     */
    public static function interpolate(array $color1, array $color2, $space, $hueMethod, $weight = 0.5, $legacyMissing = true)
    {
        if (self::fuzzyEquals($weight, 0)) {
            return $color2;
        }

        if (self::fuzzyEquals($weight, 1)) {
            return $color1;
        }

        $inSpace1 = self::toSpace($color1, $space);
        $inSpace2 = self::toSpace($color2, $space);

        // a missing channel takes the value of the channel of the other color
        $channel1_0 = $inSpace1[1] ?? $inSpace2[1];
        $channel1_1 = $inSpace1[2] ?? $inSpace2[2];
        $channel1_2 = $inSpace1[3] ?? $inSpace2[3];
        $channel2_0 = $inSpace2[1] ?? $inSpace1[1];
        $channel2_1 = $inSpace2[2] ?? $inSpace1[2];
        $channel2_2 = $inSpace2[3] ?? $inSpace1[3];

        $alphaOrNull1 = self::alphaOrNull($color1);
        $alphaOrNull2 = self::alphaOrNull($color2);
        $alpha1 = $alphaOrNull1 ?? ($alphaOrNull2 ?? 0);
        $alpha2 = $alphaOrNull2 ?? ($alphaOrNull1 ?? 0);

        $thisMultiplier = ($alphaOrNull1 ?? 1) * $weight;
        $otherMultiplier = ($alphaOrNull2 ?? 1) * (1 - $weight);

        $mixedAlpha = $alphaOrNull1 === null && $alphaOrNull2 === null
            ? null
            : $alpha1 * $weight + $alpha2 * (1 - $weight);
        $divisor = $mixedAlpha ?? 1;

        $mixed0 = $channel1_0 === null
            ? null
            : self::divide($channel1_0 * $thisMultiplier + $channel2_0 * $otherMultiplier, $divisor);
        $mixed1 = $channel1_1 === null
            ? null
            : self::divide($channel1_1 * $thisMultiplier + $channel2_1 * $otherMultiplier, $divisor);
        $mixed2 = $channel1_2 === null
            ? null
            : self::divide($channel1_2 * $thisMultiplier + $channel2_2 * $otherMultiplier, $divisor);

        switch ($space) {
            case 'hsl':
            case 'hwb':
                $mixed = self::make(
                    $space,
                    $channel1_0 === null
                        ? null
                        : self::interpolateHues($channel1_0, $channel2_0, $hueMethod ?? 'shorter', $weight),
                    $mixed1,
                    $mixed2,
                    $mixedAlpha
                );
                break;

            case 'lch':
            case 'oklch':
                $mixed = self::make(
                    $space,
                    $mixed0,
                    $mixed1,
                    $channel1_2 === null
                        ? null
                        : self::interpolateHues($channel1_2, $channel2_2, $hueMethod ?? 'shorter', $weight),
                    $mixedAlpha
                );
                break;

            default:
                $mixed = self::make($space, $mixed0, $mixed1, $mixed2, $mixedAlpha);
        }

        return self::toSpace($mixed, $color1['space'] ?? 'rgb', $legacyMissing);
    }

    /**
     * A division which gives infinity or NaN where PHP throws
     *
     * @param float|int $a
     * @param float|int $b
     *
     * @return float|int
     */
    private static function divide($a, $b)
    {
        return $b == 0 ? fdiv($a, $b) : $a / $b;
    }

    /**
     * @param float|int $hue1
     * @param float|int $hue2
     * @param string    $method
     * @param float|int $weight
     *
     * @return float|int
     */
    private static function interpolateHues($hue1, $hue2, $method, $weight)
    {
        // Algorithms from https://www.w3.org/TR/css-color-4/#hue-interpolation
        $difference = $hue2 - $hue1;

        switch ($method) {
            case 'shorter':
                if ($difference > 180) {
                    $hue1 += 360;
                } elseif ($difference < -180) {
                    $hue2 += 360;
                }
                break;

            case 'longer':
                if ($difference > 0 && $difference < 180) {
                    $hue2 += 360;
                } elseif ($difference > -180 && $difference <= 0) {
                    $hue1 += 360;
                }
                break;

            case 'increasing':
                if ($hue2 < $hue1) {
                    $hue2 += 360;
                }
                break;

            case 'decreasing':
                if ($hue1 < $hue2) {
                    $hue1 += 360;
                }
                break;
        }

        return $hue1 * $weight + $hue2 * (1 - $weight);
    }

    /**
     * Whether two colors are equal: the legacy colors are compared as RGB
     * colors, the other ones are equal in the same space only
     *
     * @param array<mixed> $color1
     * @param array<mixed> $color2
     *
     * @return bool
     */
    public static function equals(array $color1, array $color2)
    {
        $space1 = $color1['space'] ?? 'rgb';
        $space2 = $color2['space'] ?? 'rgb';

        if (self::isLegacySpace($space1)) {
            if (! self::isLegacySpace($space2)) {
                return false;
            }

            if (! self::fuzzyEqualsNullable(self::alphaOrNull($color1), self::alphaOrNull($color2))) {
                return false;
            }

            if ($space1 !== $space2) {
                $color1 = self::toSpace($color1, 'rgb');
                $color2 = self::toSpace($color2, 'rgb');

                if (! self::fuzzyEqualsNullable(self::alphaOrNull($color1), self::alphaOrNull($color2))) {
                    return false;
                }
            }

            return self::fuzzyEqualsNullable($color1[1], $color2[1])
                && self::fuzzyEqualsNullable($color1[2], $color2[2])
                && self::fuzzyEqualsNullable($color1[3], $color2[3]);
        }

        return $space1 === $space2
            && self::fuzzyEqualsNullable($color1[1], $color2[1])
            && self::fuzzyEqualsNullable($color1[2], $color2[2])
            && self::fuzzyEqualsNullable($color1[3], $color2[3])
            && self::fuzzyEqualsNullable(self::alphaOrNull($color1), self::alphaOrNull($color2));
    }
}
