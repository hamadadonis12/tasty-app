<?php

declare(strict_types=1);

namespace App\Support\Pdf;

/**
 * A very small PDF writer: pages of text lines in Helvetica.
 *
 * Settlement statements only need a printable list of figures, and no PDF
 * library is installed (the package registry cannot be reached from the build
 * machines). This writes valid PDF 1.4 by hand: one Helvetica font with
 * WinAnsi encoding, so French accents print, and a new page whenever the
 * current one is full.
 */
final class SimplePdf
{
    private const WIDTH = 595;   // A4, in points

    private const HEIGHT = 842;

    private const MARGIN = 50;

    /** @var list<list<array{x: int, y: int, size: int, bold: bool, text: string}>> */
    private array $pages = [[]];

    private int $y = self::HEIGHT - self::MARGIN;

    public function line(string $text, int $size = 10, bool $bold = false, int $indent = 0): self
    {
        $height = (int) round($size * 1.5);

        if ($this->y - $height < self::MARGIN) {
            $this->pages[] = [];
            $this->y = self::HEIGHT - self::MARGIN;
        }

        $this->y -= $height;
        $this->pages[array_key_last($this->pages)][] = [
            'x' => self::MARGIN + $indent, 'y' => $this->y, 'size' => $size, 'bold' => $bold, 'text' => $text,
        ];

        return $this;
    }

    /**
     * Several columns on one line, at fixed x offsets from the margin.
     *
     * @param  array<int, string>  $cells  offset => text
     */
    public function row(array $cells, int $size = 9, bool $bold = false): self
    {
        $first = true;
        foreach ($cells as $offset => $text) {
            if ($first) {
                $this->line($text, $size, $bold, $offset);
                $first = false;

                continue;
            }

            $this->pages[array_key_last($this->pages)][] = [
                'x' => self::MARGIN + $offset, 'y' => $this->y, 'size' => $size, 'bold' => $bold, 'text' => $text,
            ];
        }

        return $this;
    }

    public function gap(int $points = 8): self
    {
        $this->y -= $points;

        return $this;
    }

    public function render(): string
    {
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';

        $kids = [];
        $next = 5;
        foreach ($this->pages as $page) {
            $stream = '';
            foreach ($page as $t) {
                $stream .= sprintf("BT /%s %d Tf %d %d Td (%s) Tj ET\n", $t['bold'] ? 'F2' : 'F1', $t['size'], $t['x'], $t['y'], self::escape($t['text']));
            }

            $contentId = $next++;
            $pageId = $next++;
            $objects[$contentId] = '<< /Length '.strlen($stream)." >>\nstream\n".$stream.'endstream';
            $objects[$pageId] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %d %d] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>',
                self::WIDTH, self::HEIGHT, $contentId);
            $kids[] = $pageId.' 0 R';
        }

        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($kids).' >>';
        ksort($objects);

        // The binary-marker comment PDF readers expect, built from bytes
        // rather than written as a literal.
        $out = "%PDF-1.4\n%".implode('', array_map('chr', [0xE2, 0xE3, 0xCF, 0xD3]))."\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($out);
            $out .= $id." 0 obj\n".$body."\nendobj\n";
        }

        $xref = strlen($out);
        $out .= 'xref'."\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $out .= sprintf("%010d 00000 n \n", $offset);
        }
        $out .= 'trailer'."\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";

        return $out;
    }

    private static function escape(string $text): string
    {
        $encoded = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $text);
        if ($encoded === false) {
            $encoded = preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '';
        }

        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $encoded);
    }
}
