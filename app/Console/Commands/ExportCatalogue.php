<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\ProductImage;
use App\Services\FileManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Throwable;

class ExportCatalogue extends Command
{
    protected $signature = 'catalogue:export {path? : Path of the .xlsx file to create}';

    protected $description = 'Export the product catalogue to an Excel file, with each product image embedded';

    private const IMAGE_MAX_EDGE = 360;

    private const IMAGE_CELL_WIDTH = 22;

    private const IMAGE_ROW_HEIGHT = 96;

    public function handle(): int
    {
        if (! extension_loaded('gd') || ! extension_loaded('zip')) {
            $this->error('The GD and ZIP PHP extensions are required to build the catalogue workbook.');

            return self::FAILURE;
        }

        $this->raiseMemoryLimit();

        $products = Product::query()
            ->with(['subcategory.category', 'mainImage', 'images', 'stock', 'tags'])
            ->get()
            ->sortBy(fn (Product $product) => mb_strtolower(implode('|', [
                $product->subcategory?->category?->arabic_name ?? '',
                $product->subcategory?->arabic_name ?? '',
                $product->arabic_name ?? '',
            ])))
            ->values();

        if ($products->isEmpty()) {
            $this->warn('The catalogue is empty. No file was written.');

            return self::SUCCESS;
        }

        $path = $this->outputPath();
        $directory = dirname($path);
        if (! is_dir($directory) && ! mkdir($directory, 0755, true) && ! is_dir($directory)) {
            $this->error("Could not create {$directory}.");

            return self::FAILURE;
        }
        if (! is_writable($directory)) {
            $this->error("Cannot write to {$directory}. Pass a writable path, for example: php artisan catalogue:export ~/Desktop/catalogue.xlsx");

            return self::FAILURE;
        }

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Catalogue');
        $this->writeHeader($sheet);

        $temporaryFiles = [];
        $missingImages = 0;
        $bar = $this->output->createProgressBar($products->count());
        $bar->start();

        try {
            foreach ($products as $index => $product) {
                $row = $index + 2;
                $this->writeProduct($sheet, $product, $row);

                $imageFile = $this->embedImage($sheet, $product, $row);
                if ($imageFile === null) {
                    $missingImages++;
                } else {
                    $temporaryFiles[] = $imageFile;
                }

                $bar->advance();
            }

            $lastRow = $products->count() + 1;
            $this->finishSheet($sheet, $lastRow);

            $writer = new Xlsx($spreadsheet);
            $writer->save($path);
        } catch (Throwable $exception) {
            $bar->clear();
            $this->error($exception->getMessage());

            return self::FAILURE;
        } finally {
            $bar->finish();
            $this->newLine(2);
            $spreadsheet->disconnectWorksheets();
            unset($spreadsheet);

            foreach ($temporaryFiles as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }

        $this->info("Wrote {$products->count()} products to {$path}");
        if ($missingImages > 0) {
            $this->warn("{$missingImages} products had no usable image and were exported without a photo.");
        }

        return self::SUCCESS;
    }

    private function writeHeader(Worksheet $sheet): void
    {
        $headers = [
            'Image',
            'ID',
            'Arabic Name',
            'Name',
            'Category',
            'Category (EN)',
            'Subcategory',
            'Subcategory (EN)',
            'Price (EGP)',
            'Discount (EGP)',
            'Final Price (EGP)',
            'Stock',
            'Material',
            'Dimensions',
            'Topics',
            'Arabic Description',
            'Description',
            'Tags',
            'Link',
        ];

        $sheet->fromArray($headers, null, 'A1');

        $lastColumn = Coordinate::stringFromColumnIndex(count($headers));
        $sheet->getStyle("A1:{$lastColumn}1")->applyFromArray([
            'font' => [
                'bold' => true,
                'color' => ['rgb' => 'FFFFFF'],
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => '1F2933'],
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(22);

        $widths = [
            'A' => self::IMAGE_CELL_WIDTH,
            'B' => 8,
            'C' => 28,
            'D' => 28,
            'E' => 22,
            'F' => 22,
            'G' => 24,
            'H' => 24,
            'I' => 14,
            'J' => 16,
            'K' => 18,
            'L' => 10,
            'M' => 22,
            'N' => 22,
            'O' => 24,
            'P' => 40,
            'Q' => 40,
            'R' => 24,
            'S' => 36,
        ];
        foreach ($widths as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
    }

    private function writeProduct(Worksheet $sheet, Product $product, int $row): void
    {
        $price = (float) $product->price;
        $discount = (float) $product->offer;
        $subcategory = $product->subcategory;
        $category = $subcategory?->category;

        $sheet->fromArray([
            null,
            $product->id,
            $this->cellText($product->arabic_name),
            $this->cellText($product->name),
            $this->cellText($category?->arabic_name),
            $this->cellText($category?->name),
            $this->cellText($subcategory?->arabic_name),
            $this->cellText($subcategory?->name),
            $price,
            $discount,
            $price - $discount,
            (int) $product->stock->sum('amount'),
            $this->cellText($product->material),
            $this->cellText($product->dimensions),
            $this->cellText($product->handled_topics),
            $this->cellText($product->arabic_desc),
            $this->cellText($product->desc),
            $this->cellText($product->tags->pluck('name')->implode(', ')),
            url('product/'.$product->id),
        ], null, "A{$row}");

        $sheet->getRowDimension($row)->setRowHeight(self::IMAGE_ROW_HEIGHT);
        $sheet->getStyle("A{$row}:S{$row}")->getAlignment()
            ->setVertical(Alignment::VERTICAL_CENTER)
            ->setWrapText(true);
        $sheet->getStyle("I{$row}:K{$row}")->getNumberFormat()->setFormatCode('#,##0.00');
    }

    private function embedImage(Worksheet $sheet, Product $product, int $row): ?string
    {
        $image = $product->mainImage ?? $product->images->sortBy('id')->first();
        $contents = $this->imageContents($image);
        if ($contents === null) {
            return null;
        }

        $file = $this->resizedJpeg($contents);
        if ($file === null) {
            return null;
        }

        $drawing = new Drawing;
        $drawing->setName($this->cellText($product->arabic_name ?: $product->name) ?: 'Product '.$product->id);
        $drawing->setPath($file);
        $drawing->setWidthAndHeight(150, 110);
        $drawing->setOffsetX(8);
        $drawing->setOffsetY(6);
        $drawing->setCoordinates("A{$row}");
        $drawing->setWorksheet($sheet);

        return $file;
    }

    private function imageContents(?ProductImage $image): ?string
    {
        $path = $image?->getRawOriginal('image_url');
        if (! is_string($path) || $path === '') {
            return null;
        }

        if ($this->isRemoteUrl($path)) {
            return $this->download($path);
        }

        $url = FileManager::get($path);
        if ($this->isRemoteUrl($url)) {
            $contents = $this->download($url);
            if ($contents !== null) {
                return $contents;
            }
        }

        try {
            $contents = Storage::get($path);

            return is_string($contents) && $contents !== '' ? $contents : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function download(string $url): ?string
    {
        try {
            $response = Http::timeout(30)->get($url);
            if (! $response->successful()) {
                return null;
            }

            $body = $response->body();

            return $body === '' ? null : $body;
        } catch (Throwable) {
            return null;
        }
    }

    private function isRemoteUrl(mixed $value): bool
    {
        return is_string($value) && (str_starts_with($value, 'http://') || str_starts_with($value, 'https://'));
    }

    private function resizedJpeg(string $contents): ?string
    {
        $source = @imagecreatefromstring($contents);
        if ($source === false) {
            return null;
        }

        $width = imagesx($source);
        $height = imagesy($source);
        if ($width < 1 || $height < 1) {
            imagedestroy($source);

            return null;
        }

        $scale = min(self::IMAGE_MAX_EDGE / $width, self::IMAGE_MAX_EDGE / $height, 1);
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefill($canvas, 0, 0, $white);
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
        imagedestroy($source);

        $temporary = tempnam(sys_get_temp_dir(), 'catalogue-');
        if ($temporary === false) {
            imagedestroy($canvas);

            return null;
        }

        $jpeg = $temporary.'.jpg';
        $written = imagejpeg($canvas, $jpeg, 82);
        imagedestroy($canvas);
        @unlink($temporary);

        if ($written !== true) {
            if (is_file($jpeg)) {
                unlink($jpeg);
            }

            return null;
        }

        return $jpeg;
    }

    private function finishSheet(Worksheet $sheet, int $lastRow): void
    {
        $sheet->setAutoFilter("A1:S{$lastRow}");
        $sheet->freezePane('A2');
        $sheet->getStyle("A1:S{$lastRow}")->applyFromArray([
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => 'E4E7EB'],
                ],
            ],
        ]);
        $sheet->getStyle('A1:S1')->applyFromArray([
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => '1F2933'],
                ],
            ],
        ]);

        $page = $sheet->getPageSetup();
        $page->setOrientation(PageSetup::ORIENTATION_LANDSCAPE);
        $page->setPaperSize(PageSetup::PAPERSIZE_A4);
        $page->setFitToWidth(1);
        $page->setFitToHeight(0);
        $page->setRowsToRepeatAtTopByStartAndEnd(1, 1);
        $sheet->getHeaderFooter()->setOddFooter('&LVine catalogue&RPage &P of &N');
    }

    private function outputPath(): string
    {
        $path = $this->argument('path');

        if (! is_string($path) || $path === '') {
            $directory = is_writable(storage_path('app')) ? storage_path('app') : base_path();

            return $directory.'/catalogue-'.now()->format('Y-m-d').'.xlsx';
        }

        if (! str_starts_with($path, '/')) {
            $path = base_path($path);
        }

        if (is_dir($path)) {
            $path = rtrim($path, '/').'/catalogue-'.now()->format('Y-m-d').'.xlsx';
        }

        if (! str_ends_with(strtolower($path), '.xlsx')) {
            $path .= '.xlsx';
        }

        return $path;
    }

    private function cellText(mixed $value): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $value)) ?? '');

        return mb_substr($text, 0, 32000);
    }

    private function raiseMemoryLimit(): void
    {
        $current = ini_get('memory_limit');
        if ($current === false || $current === '-1') {
            return;
        }

        $number = (int) $current;
        $unit = strtoupper(substr(trim($current), -1));
        $bytes = match ($unit) {
            'G' => $number * 1024 * 1024 * 1024,
            'M' => $number * 1024 * 1024,
            'K' => $number * 1024,
            default => (int) $current,
        };

        if ($bytes < 512 * 1024 * 1024) {
            ini_set('memory_limit', '512M');
        }
    }
}
