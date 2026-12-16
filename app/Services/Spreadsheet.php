<?php

namespace App\Services;

use DateTimeInterface;
use Generator;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\CSV\Options as CsvReaderOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Reads and writes CSV and Excel (.xlsx) files with openspout, streaming rows so large files stay in constant
 * memory. Used by product import (FR-CAT add-on) and the Excel exports (FR-INV-11, reports).
 */
class Spreadsheet
{
    public const FORMATS = ['xlsx', 'csv'];

    /**
     * Rows of the first sheet as lists of trimmed strings, keyed by 1-based row number.
     *
     * @return Generator<int, list<string>>
     */
    public function rows(string $path, string $extension): Generator
    {
        $reader = strtolower($extension) === 'xlsx'
            ? new XlsxReader
            : new CsvReader(new CsvReaderOptions);

        $reader->open($path);

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $index => $row) {
                    yield $index => array_map($this->toString(...), $row->toArray());
                }

                break;
            }
        } finally {
            $reader->close();
        }
    }

    /**
     * A download response for the rows; CSV gets a UTF-8 BOM (openspout's default) so Excel shows Arabic correctly.
     *
     * @param  list<string>  $header
     * @param  iterable<list<string|int|float|null>>  $rows
     */
    public function download(string $baseName, array $header, iterable $rows, string $format = 'xlsx'): BinaryFileResponse
    {
        $format = in_array($format, self::FORMATS, true) ? $format : 'xlsx';
        $path = tempnam(sys_get_temp_dir(), 'export');

        $writer = $format === 'xlsx' ? new XlsxWriter : new CsvWriter;
        $writer->openToFile($path);

        $writer->addRow(Row::fromValues($header));

        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues(array_values($row)));
        }

        $writer->close();

        return response()
            ->download($path, "{$baseName}.{$format}", [
                'Content-Type' => $format === 'xlsx'
                    ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
                    : 'text/csv; charset=UTF-8',
            ])
            ->deleteFileAfterSend();
    }

    private function toString(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
            is_bool($value) => $value ? '1' : '0',
            is_float($value) && floor($value) === $value => (string) (int) $value,
            default => trim((string) $value),
        };
    }
}
