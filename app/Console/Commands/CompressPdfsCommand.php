<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;

#[Signature('pdf:compress {--quality=ebook : Compression quality: screen (max), ebook (balanced), printer (high quality)}')]
#[Description('Compress all PDFs from public/pdf and save to public/pdf-compressed')]
class CompressPdfsCommand extends Command
{
    public function handle(): int
    {
        $result = Process::run('which gs');

        if ($result->failed()) {
            $this->error('Ghostscript (gs) is not installed. Please install it first.');

            return self::FAILURE;
        }

        $quality = $this->option('quality');
        $validQualities = ['screen', 'ebook', 'printer'];

        if (! in_array($quality, $validQualities)) {
            $this->error("Invalid quality '{$quality}'. Use: screen, ebook, or printer.");

            return self::FAILURE;
        }

        $inputDir = public_path('pdf');
        $outputDir = public_path('pdf-compressed');

        if (! is_dir($inputDir)) {
            $this->error("Input directory does not exist: {$inputDir}");

            return self::FAILURE;
        }

        if (! is_dir($outputDir)) {
            mkdir($outputDir, 0755, true);
        }

        $files = $this->findPdfs($inputDir);

        if (empty($files)) {
            $this->warn('No PDF files found in public/pdf.');

            return self::SUCCESS;
        }

        $this->info("Compressing {$this->count($files)} PDF(s) with '{$quality}' quality...");
        $this->newLine();

        $totalOriginal = 0;
        $totalCompressed = 0;
        $processed = 0;

        foreach ($files as $file) {
            $relativePath = str_replace($inputDir.'/', '', $file);
            $outputFile = $outputDir.'/'.$relativePath;
            $outputFileDir = dirname($outputFile);

            if (! is_dir($outputFileDir)) {
                mkdir($outputFileDir, 0755, true);
            }

            $originalSize = filesize($file);
            $totalOriginal += $originalSize;

            $this->components->task($relativePath, function () use ($file, $outputFile, $quality, &$totalCompressed, &$processed) {
                $result = Process::timeout(300)->run([
                    'gs',
                    '-sDEVICE=pdfwrite',
                    '-dCompatibilityLevel=1.4',
                    "-dPDFSETTINGS=/{$quality}",
                    '-dNOPAUSE',
                    '-dBATCH',
                    '-dQUIET',
                    "-sOutputFile={$outputFile}",
                    $file,
                ]);

                if ($result->failed()) {
                    return false;
                }

                $totalCompressed += filesize($outputFile);
                $processed++;

                return true;
            });

            if (file_exists($outputFile)) {
                $compressedSize = filesize($outputFile);
                $saved = $originalSize - $compressedSize;
                $percent = $originalSize > 0 ? round(($saved / $originalSize) * 100, 1) : 0;

                if ($compressedSize >= $originalSize) {
                    unlink($outputFile);
                    rename($file, $outputFile);
                    $this->line("  {$this->formatBytes($originalSize)} (kept original, compression increased size)");
                    $totalCompressed = $totalCompressed - $compressedSize + $originalSize;
                } else {
                    $this->line("  {$this->formatBytes($originalSize)} → {$this->formatBytes($compressedSize)} (saved {$percent}%)");
                    unlink($file);
                }

                $this->removeEmptyParentDirs(dirname($file), $inputDir);
            }
        }

        $this->newLine();
        $totalSaved = $totalOriginal - $totalCompressed;
        $this->info("Done! {$processed}/".count($files).' files compressed.');
        $this->info("Total: {$this->formatBytes($totalOriginal)} → {$this->formatBytes($totalCompressed)} (saved {$this->formatBytes($totalSaved)})");

        return self::SUCCESS;
    }

    private function removeEmptyParentDirs(string $dir, string $stopAt): void
    {
        while ($dir !== $stopAt && is_dir($dir) && count(scandir($dir)) === 2) {
            rmdir($dir);
            $dir = dirname($dir);
        }
    }

    /**
     * @return list<string>
     */
    private function findPdfs(string $directory): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && strtolower($file->getExtension()) === 'pdf') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    private function count(array $items): int
    {
        return count($items);
    }

    private function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0;

        while ($bytes >= 1024 && $i < count($units) - 1) {
            $bytes /= 1024;
            $i++;
        }

        return round($bytes, 2).' '.$units[$i];
    }
}
