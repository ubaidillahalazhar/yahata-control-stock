<?php

namespace App\Console\Commands;

use App\Services\ToolLayoutImportService;
use Illuminate\Console\Command;

class ImportToolLayoutCommand extends Command
{
    protected $signature = 'tooling:import-layout
        {file : Path file Excel layout (mis. storage/app/LAYOUT TOOL STOCK NEW.xlsx)}
        {--zone=Ruang Tooling Utama : Nama ruang/zona awal}
        {--reset : Hapus layout & rack_location lama lalu bangun ulang dari Excel}';

    protected $description = 'Import layout rak & box QR dari Excel (Sheet3 + Sheet4)';

    public function handle(ToolLayoutImportService $service): int
    {
        $path = (string) $this->argument('file');
        if (! is_file($path)) {
            $this->error("File tidak ditemukan: {$path}");

            return self::FAILURE;
        }

        $result = $service->importFromPath(
            filePath: $path,
            zoneName: (string) $this->option('zone'),
            resetOldData: (bool) $this->option('reset'),
        );

        $this->info(sprintf(
            'Selesai! %d slot (%d FREE), %d kelompok box QR, %d box fisik, %d item tooling auto-link.',
            $result['slots'],
            $result['free_slots'],
            $result['boxes'],
            $result['total_physical_boxes'],
            $result['linked_tools'],
        ));

        return self::SUCCESS;
    }
}