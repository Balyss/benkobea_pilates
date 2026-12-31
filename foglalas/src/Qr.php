<?php
declare(strict_types=1);

/** QR-kód PNG-ben, képkezelő bővítmény (GD) nélkül. A kódot a lib/qrcode számolja ki. */
final class Qr
{
    private const MARGIN = 4; // a szabvány szerinti üres szegély, enélkül sok telefon nem olvassa be

    public static function png(string $text, int $scale = 6): string
    {
        require_once __DIR__ . '/../lib/qrcode/qrcode.php';
        $qr = QRCode::getMinimumQRCode($text, QR_ERROR_CORRECT_LEVEL_M);
        $n = $qr->getModuleCount();
        $size = ($n + 2 * self::MARGIN) * $scale;
        $pixels = '';
        for ($y = -self::MARGIN; $y < $n + self::MARGIN; $y++) {
            $bits = '';
            for ($x = -self::MARGIN; $x < $n + self::MARGIN; $x++) {
                $dark = $y >= 0 && $y < $n && $x >= 0 && $x < $n && $qr->isDark($y, $x);
                $bits .= str_repeat($dark ? '0' : '1', $scale);
            }
            $line = "\0" . implode('', array_map(fn ($b) => chr(bindec(str_pad($b, 8, '1'))), str_split($bits, 8)));
            $pixels .= str_repeat($line, $scale);
        }
        $chunk = fn (string $type, string $data) => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        // 1 bites szürkeárnyalatos kép: 0 = fekete, 1 = fehér
        return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNC5', $size, $size, 1, 0, 0, 0, 0))
            . $chunk('IDAT', gzcompress($pixels)) . $chunk('IEND', '');
    }
}
