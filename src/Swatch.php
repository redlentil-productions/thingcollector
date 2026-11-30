<?php

/**
 * An approximate color from a photo: the median of the pixels in a box (a dab of paint
 * on a can's label), corrected for the light the photo was taken in by a second box of
 * blank label paper, which should be close to white. Uses PHP's GD extension; without it
 * there is simply no swatch.
 *
 * Good enough to recognise a can at a glance, not to match paint: phone cameras and
 * screens aren't color-accurate. The color ID and tint formula are what a store needs.
 */
final class Swatch
{
    /** What the label paper is taken to be: nearly white (paper is rarely pure white). */
    const PAPER = 245;
    /** Most a channel is brightened, so a very dark photo isn't turned into noise. */
    const MAX_GAIN = 4.0;

    public static function available(): bool
    {
        return function_exists('imagecreatefromstring');
    }

    /**
     * @param array $box   ['x0','y0','x1','y1'] in pixels of this photo: the paint
     * @param array|null $paper the same for blank label paper, or null
     * @return array{hex:string,raw:string,balanced:bool}|null null if it can't be measured
     */
    public static function fromPhoto(string $bytes, array $box, $paper = null)
    {
        if (!self::available()) {
            return null;
        }
        $im = @imagecreatefromstring($bytes);
        if ($im === false) {
            return null;
        }
        try {
            if (!imageistruecolor($im)) {
                imagepalettetotruecolor($im);
            }
            $w = imagesx($im);
            $h = imagesy($im);
            // The middle half of the box: the model's boxes are approximate, and a dab's
            // edges blur into the paper around it.
            $dab = self::median($im, $w, $h, $box, 0.25);
            if ($dab === null) {
                return null;
            }
            $out = $dab;
            $balanced = false;
            $white = $paper ? self::median($im, $w, $h, $paper, 0.2) : null;
            if ($white !== null && min($white) >= 40 && array_sum($white) > array_sum($dab)) {
                foreach ([0, 1, 2] as $c) {
                    $out[$c] = (int)min(255, round($dab[$c] * min(self::MAX_GAIN, self::PAPER / $white[$c])));
                }
                $balanced = true;
            }
            return ['hex' => self::hex($out), 'raw' => self::hex($dab), 'balanced' => $balanced];
        } finally {
            imagedestroy($im);
        }
    }

    /** Median R, G, B of the box's middle (shrunk by $inset on each side), or null if too small. */
    private static function median($im, int $w, int $h, array $box, float $inset)
    {
        $x0 = (float)($box['x0'] ?? 0);
        $y0 = (float)($box['y0'] ?? 0);
        $x1 = (float)($box['x1'] ?? 0);
        $y1 = (float)($box['y1'] ?? 0);
        if ($x1 < $x0) {
            list($x0, $x1) = [$x1, $x0];
        }
        if ($y1 < $y0) {
            list($y0, $y1) = [$y1, $y0];
        }
        $dx = ($x1 - $x0) * $inset;
        $dy = ($y1 - $y0) * $inset;
        $x0 = (int)max(0, floor($x0 + $dx));
        $y0 = (int)max(0, floor($y0 + $dy));
        $x1 = (int)min($w - 1, ceil($x1 - $dx));
        $y1 = (int)min($h - 1, ceil($y1 - $dy));
        if ($x1 - $x0 < 2 || $y1 - $y0 < 2) {
            return null;
        }
        // At most 40 x 40 samples, spread over the box.
        $sx = max(1, (int)floor(($x1 - $x0) / 40));
        $sy = max(1, (int)floor(($y1 - $y0) / 40));
        $r = $g = $b = [];
        for ($y = $y0; $y <= $y1; $y += $sy) {
            for ($x = $x0; $x <= $x1; $x += $sx) {
                $rgb = imagecolorat($im, $x, $y);
                $r[] = ($rgb >> 16) & 0xFF;
                $g[] = ($rgb >> 8) & 0xFF;
                $b[] = $rgb & 0xFF;
            }
        }
        return [self::mid($r), self::mid($g), self::mid($b)];
    }

    private static function mid(array $v): int
    {
        sort($v);
        return $v[intdiv(count($v), 2)];
    }

    private static function hex(array $c): string
    {
        return sprintf('#%02x%02x%02x', $c[0], $c[1], $c[2]);
    }
}
