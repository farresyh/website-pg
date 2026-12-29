<?php

namespace Tests\Concerns;

/** The text a dompdf file draws, in drawing order, one string per piece. */
trait ReadsPdfText
{
    /** @return list<string> */
    private static function pdfText(string $pdf): array
    {
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $streams);
        $text = [];
        foreach ($streams[1] as $stream) {
            $content = @gzuncompress($stream);
            // A page, not a font or an image.
            if ($content === false || ! str_contains($content, ' Tf ')) {
                continue;
            }
            preg_match_all('/\[\(((?:\\\\.|[^\\\\)])*)\)\] TJ/s', $content, $pieces);
            foreach ($pieces[1] as $piece) {
                $text[] = mb_convert_encoding(preg_replace_callback('/\\\\(.)/s', fn (array $m) => ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\f"][$m[1]] ?? $m[1], $piece), 'UTF-8', 'UTF-16BE');
            }
        }

        return $text;
    }
}
