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

namespace Shyim\ScssPhp;

/**
 * CSS Colors
 *
 * @author Leaf Corcoran <leafot@gmail.com>
 *
 * @internal
 *
 * @phpstan-import-type SassColor from \Shyim\ScssPhp\Type
 */
final class Colors
{
    /**
     * Pre-built SassColor nodes for CSS named colors (O(1) lookup without string splitting).
     *
     * @var array<string, SassColor>
     */
    public static $colorNodes = [
        'aliceblue' => [Type::T_COLOR, 240, 248, 255],
        'antiquewhite' => [Type::T_COLOR, 250, 235, 215],
        'aqua' => [Type::T_COLOR, 0, 255, 255],
        'cyan' => [Type::T_COLOR, 0, 255, 255],
        'aquamarine' => [Type::T_COLOR, 127, 255, 212],
        'azure' => [Type::T_COLOR, 240, 255, 255],
        'beige' => [Type::T_COLOR, 245, 245, 220],
        'bisque' => [Type::T_COLOR, 255, 228, 196],
        'black' => [Type::T_COLOR, 0, 0, 0],
        'blanchedalmond' => [Type::T_COLOR, 255, 235, 205],
        'blue' => [Type::T_COLOR, 0, 0, 255],
        'blueviolet' => [Type::T_COLOR, 138, 43, 226],
        'brown' => [Type::T_COLOR, 165, 42, 42],
        'burlywood' => [Type::T_COLOR, 222, 184, 135],
        'cadetblue' => [Type::T_COLOR, 95, 158, 160],
        'chartreuse' => [Type::T_COLOR, 127, 255, 0],
        'chocolate' => [Type::T_COLOR, 210, 105, 30],
        'coral' => [Type::T_COLOR, 255, 127, 80],
        'cornflowerblue' => [Type::T_COLOR, 100, 149, 237],
        'cornsilk' => [Type::T_COLOR, 255, 248, 220],
        'crimson' => [Type::T_COLOR, 220, 20, 60],
        'darkblue' => [Type::T_COLOR, 0, 0, 139],
        'darkcyan' => [Type::T_COLOR, 0, 139, 139],
        'darkgoldenrod' => [Type::T_COLOR, 184, 134, 11],
        'darkgray' => [Type::T_COLOR, 169, 169, 169],
        'darkgrey' => [Type::T_COLOR, 169, 169, 169],
        'darkgreen' => [Type::T_COLOR, 0, 100, 0],
        'darkkhaki' => [Type::T_COLOR, 189, 183, 107],
        'darkmagenta' => [Type::T_COLOR, 139, 0, 139],
        'darkolivegreen' => [Type::T_COLOR, 85, 107, 47],
        'darkorange' => [Type::T_COLOR, 255, 140, 0],
        'darkorchid' => [Type::T_COLOR, 153, 50, 204],
        'darkred' => [Type::T_COLOR, 139, 0, 0],
        'darksalmon' => [Type::T_COLOR, 233, 150, 122],
        'darkseagreen' => [Type::T_COLOR, 143, 188, 143],
        'darkslateblue' => [Type::T_COLOR, 72, 61, 139],
        'darkslategray' => [Type::T_COLOR, 47, 79, 79],
        'darkslategrey' => [Type::T_COLOR, 47, 79, 79],
        'darkturquoise' => [Type::T_COLOR, 0, 206, 209],
        'darkviolet' => [Type::T_COLOR, 148, 0, 211],
        'deeppink' => [Type::T_COLOR, 255, 20, 147],
        'deepskyblue' => [Type::T_COLOR, 0, 191, 255],
        'dimgray' => [Type::T_COLOR, 105, 105, 105],
        'dimgrey' => [Type::T_COLOR, 105, 105, 105],
        'dodgerblue' => [Type::T_COLOR, 30, 144, 255],
        'firebrick' => [Type::T_COLOR, 178, 34, 34],
        'floralwhite' => [Type::T_COLOR, 255, 250, 240],
        'forestgreen' => [Type::T_COLOR, 34, 139, 34],
        'fuchsia' => [Type::T_COLOR, 255, 0, 255],
        'magenta' => [Type::T_COLOR, 255, 0, 255],
        'gainsboro' => [Type::T_COLOR, 220, 220, 220],
        'ghostwhite' => [Type::T_COLOR, 248, 248, 255],
        'gold' => [Type::T_COLOR, 255, 215, 0],
        'goldenrod' => [Type::T_COLOR, 218, 165, 32],
        'gray' => [Type::T_COLOR, 128, 128, 128],
        'grey' => [Type::T_COLOR, 128, 128, 128],
        'green' => [Type::T_COLOR, 0, 128, 0],
        'greenyellow' => [Type::T_COLOR, 173, 255, 47],
        'honeydew' => [Type::T_COLOR, 240, 255, 240],
        'hotpink' => [Type::T_COLOR, 255, 105, 180],
        'indianred' => [Type::T_COLOR, 205, 92, 92],
        'indigo' => [Type::T_COLOR, 75, 0, 130],
        'ivory' => [Type::T_COLOR, 255, 255, 240],
        'khaki' => [Type::T_COLOR, 240, 230, 140],
        'lavender' => [Type::T_COLOR, 230, 230, 250],
        'lavenderblush' => [Type::T_COLOR, 255, 240, 245],
        'lawngreen' => [Type::T_COLOR, 124, 252, 0],
        'lemonchiffon' => [Type::T_COLOR, 255, 250, 205],
        'lightblue' => [Type::T_COLOR, 173, 216, 230],
        'lightcoral' => [Type::T_COLOR, 240, 128, 128],
        'lightcyan' => [Type::T_COLOR, 224, 255, 255],
        'lightgoldenrodyellow' => [Type::T_COLOR, 250, 250, 210],
        'lightgray' => [Type::T_COLOR, 211, 211, 211],
        'lightgrey' => [Type::T_COLOR, 211, 211, 211],
        'lightgreen' => [Type::T_COLOR, 144, 238, 144],
        'lightpink' => [Type::T_COLOR, 255, 182, 193],
        'lightsalmon' => [Type::T_COLOR, 255, 160, 122],
        'lightseagreen' => [Type::T_COLOR, 32, 178, 170],
        'lightskyblue' => [Type::T_COLOR, 135, 206, 250],
        'lightslategray' => [Type::T_COLOR, 119, 136, 153],
        'lightslategrey' => [Type::T_COLOR, 119, 136, 153],
        'lightsteelblue' => [Type::T_COLOR, 176, 196, 222],
        'lightyellow' => [Type::T_COLOR, 255, 255, 224],
        'lime' => [Type::T_COLOR, 0, 255, 0],
        'limegreen' => [Type::T_COLOR, 50, 205, 50],
        'linen' => [Type::T_COLOR, 250, 240, 230],
        'maroon' => [Type::T_COLOR, 128, 0, 0],
        'mediumaquamarine' => [Type::T_COLOR, 102, 205, 170],
        'mediumblue' => [Type::T_COLOR, 0, 0, 205],
        'mediumorchid' => [Type::T_COLOR, 186, 85, 211],
        'mediumpurple' => [Type::T_COLOR, 147, 112, 219],
        'mediumseagreen' => [Type::T_COLOR, 60, 179, 113],
        'mediumslateblue' => [Type::T_COLOR, 123, 104, 238],
        'mediumspringgreen' => [Type::T_COLOR, 0, 250, 154],
        'mediumturquoise' => [Type::T_COLOR, 72, 209, 204],
        'mediumvioletred' => [Type::T_COLOR, 199, 21, 133],
        'midnightblue' => [Type::T_COLOR, 25, 25, 112],
        'mintcream' => [Type::T_COLOR, 245, 255, 250],
        'mistyrose' => [Type::T_COLOR, 255, 228, 225],
        'moccasin' => [Type::T_COLOR, 255, 228, 181],
        'navajowhite' => [Type::T_COLOR, 255, 222, 173],
        'navy' => [Type::T_COLOR, 0, 0, 128],
        'oldlace' => [Type::T_COLOR, 253, 245, 230],
        'olive' => [Type::T_COLOR, 128, 128, 0],
        'olivedrab' => [Type::T_COLOR, 107, 142, 35],
        'orange' => [Type::T_COLOR, 255, 165, 0],
        'orangered' => [Type::T_COLOR, 255, 69, 0],
        'orchid' => [Type::T_COLOR, 218, 112, 214],
        'palegoldenrod' => [Type::T_COLOR, 238, 232, 170],
        'palegreen' => [Type::T_COLOR, 152, 251, 152],
        'paleturquoise' => [Type::T_COLOR, 175, 238, 238],
        'palevioletred' => [Type::T_COLOR, 219, 112, 147],
        'papayawhip' => [Type::T_COLOR, 255, 239, 213],
        'peachpuff' => [Type::T_COLOR, 255, 218, 185],
        'peru' => [Type::T_COLOR, 205, 133, 63],
        'pink' => [Type::T_COLOR, 255, 192, 203],
        'plum' => [Type::T_COLOR, 221, 160, 221],
        'powderblue' => [Type::T_COLOR, 176, 224, 230],
        'purple' => [Type::T_COLOR, 128, 0, 128],
        'red' => [Type::T_COLOR, 255, 0, 0],
        'rosybrown' => [Type::T_COLOR, 188, 143, 143],
        'royalblue' => [Type::T_COLOR, 65, 105, 225],
        'saddlebrown' => [Type::T_COLOR, 139, 69, 19],
        'salmon' => [Type::T_COLOR, 250, 128, 114],
        'sandybrown' => [Type::T_COLOR, 244, 164, 96],
        'seagreen' => [Type::T_COLOR, 46, 139, 87],
        'seashell' => [Type::T_COLOR, 255, 245, 238],
        'sienna' => [Type::T_COLOR, 160, 82, 45],
        'silver' => [Type::T_COLOR, 192, 192, 192],
        'skyblue' => [Type::T_COLOR, 135, 206, 235],
        'slateblue' => [Type::T_COLOR, 106, 90, 205],
        'slategray' => [Type::T_COLOR, 112, 128, 144],
        'slategrey' => [Type::T_COLOR, 112, 128, 144],
        'snow' => [Type::T_COLOR, 255, 250, 250],
        'springgreen' => [Type::T_COLOR, 0, 255, 127],
        'steelblue' => [Type::T_COLOR, 70, 130, 180],
        'tan' => [Type::T_COLOR, 210, 180, 140],
        'teal' => [Type::T_COLOR, 0, 128, 128],
        'thistle' => [Type::T_COLOR, 216, 191, 216],
        'tomato' => [Type::T_COLOR, 255, 99, 71],
        'turquoise' => [Type::T_COLOR, 64, 224, 208],
        'violet' => [Type::T_COLOR, 238, 130, 238],
        'wheat' => [Type::T_COLOR, 245, 222, 179],
        'white' => [Type::T_COLOR, 255, 255, 255],
        'whitesmoke' => [Type::T_COLOR, 245, 245, 245],
        'yellow' => [Type::T_COLOR, 255, 255, 0],
        'yellowgreen' => [Type::T_COLOR, 154, 205, 50],
        'rebeccapurple' => [Type::T_COLOR, 102, 51, 153],
        'transparent' => [Type::T_COLOR, 0, 0, 0, 0],
    ];

    /**
     * Convert named color in a [r,g,b[,a]] array
     *
     * @param string $colorName
     *
     * @return int[]|null
     */
    public static function colorNameToRGBa($colorName)
    {
        if (\is_string($colorName) && isset(self::$colorNodes[$colorName])) {
            $node = self::$colorNodes[$colorName];

            return isset($node[4]) ? [(int) $node[1], (int) $node[2], (int) $node[3], (int) $node[4]] : [(int) $node[1], (int) $node[2], (int) $node[3]];
        }

        return null;
    }

    /**
     * Reverse conversion : from RGBA to a color name if possible
     *
     * @param int|float|string $r a number, or what stands for one
     * @param int|float|string $g
     * @param int|float|string $b
     * @param int|float|string $a
     *
     * @return string|null
     */
    public static function RGBaToColorName($r, $g, $b, $a = 1)
    {
        static $reverseColorTable = null;

        if (! is_numeric($r) || ! is_numeric($g) || ! is_numeric($b) || ! is_numeric($a)) {
            return null;
        }

        if ($a < 1) {
            return null;
        }

        if (\is_null($reverseColorTable)) {
            $reverseColorTable = [];

            foreach (self::$colorNodes as $name => $node) {
                if (
                    ! isset($node[4]) &&
                    ! isset($reverseColorTable[(int) $node[1]][(int) $node[2]][(int) $node[3]])
                ) {
                    $reverseColorTable[(int) $node[1]][(int) $node[2]][(int) $node[3]] = $name;
                }
            }
        }

        if (isset($reverseColorTable[\intval($r)][\intval($g)][\intval($b)])) {
            return $reverseColorTable[\intval($r)][\intval($g)][\intval($b)];
        }

        return null;
    }
}
