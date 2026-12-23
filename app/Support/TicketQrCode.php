<?php

namespace App\Support;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use Illuminate\Support\HtmlString;

final class TicketQrCode
{
    public static function png(string $code, int $requestedSize = 200): string
    {
        $matrix = Encoder::encode($code, ErrorCorrectionLevel::M(), 'UTF-8')->getMatrix();
        $modules = $matrix->getWidth() + 8;
        $scale = max(2, min(16, (int) ceil($requestedSize / $modules)));
        $size = $modules * $scale;
        $pixels = '';
        for ($y = 0; $y < $size; $y++) {
            $pixels .= "\0";
            $my = intdiv($y, $scale) - 4;
            for ($x = 0; $x < $size; $x++) {
                $mx = intdiv($x, $scale) - 4;
                $dark = $mx >= 0 && $my >= 0 && $mx < $matrix->getWidth() && $my < $matrix->getHeight() && $matrix->get($mx, $my) === 1;
                $pixels .= $dark ? "\0" : "\xff";
            }
        }
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        return "\x89PNG\r\n\x1a\n"
            . $chunk('IHDR', pack('NNCCCCC', $size, $size, 8, 0, 0, 0, 0))
            . $chunk('IDAT', gzcompress($pixels, 9)) . $chunk('IEND', '');
    }

    public static function svg(string $code, int $size = 180): HtmlString
    {
        // The established QR encoder supplies the modules; SVG needs no XML extension.
        $matrix = Encoder::encode($code, ErrorCorrectionLevel::M(), 'UTF-8')->getMatrix();
        $quietZone = 4;
        $dimension = $matrix->getWidth() + $quietZone * 2;
        $path = '';
        for ($y = 0; $y < $matrix->getHeight(); $y++) {
            for ($x = 0; $x < $matrix->getWidth(); $x++) {
                if ($matrix->get($x, $y) === 1) {
                    $path .= 'M'.($x + $quietZone).' '.($y + $quietZone).'h1v1h-1z';
                }
            }
        }
        $size = max(64, min(1024, $size));

        return new HtmlString('<svg xmlns="http://www.w3.org/2000/svg" width="'.$size.'" height="'.$size.'" viewBox="0 0 '.$dimension.' '.$dimension.'" role="img" aria-label="Ticket QR code" shape-rendering="crispEdges"><rect width="100%" height="100%" fill="#fff"/><path d="'.$path.'" fill="#000"/></svg>');
    }
}
