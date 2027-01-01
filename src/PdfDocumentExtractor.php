<?php

declare(strict_types=1);

namespace Raasaad\Resilience;

/** Common contract for bounded PDF text-layer extraction and OCR fallback. */
interface PdfDocumentExtractor
{
    /** Stable version includes material extraction configuration. */
    public function version(): string;

    /** @return array{documents:list<array{path:string,text:string,characters:int}>,total_characters:int,pages:int} */
    public function extract(string $pdfPath, string $workDirectory): array;
}
