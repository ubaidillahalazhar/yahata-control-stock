<?php

namespace Tests\Feature;

use App\Http\Requests\ImportMasterRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class MasterUploadLimitTest extends TestCase
{
    public function test_master_file_up_to_20_mb_is_accepted(): void
    {
        $this->assertFalse($this->failsWithSize(20480));
    }

    public function test_master_file_over_20_mb_is_rejected(): void
    {
        $this->assertTrue($this->failsWithSize(20481));
    }

    private function failsWithSize(int $kilobytes): bool
    {
        $rules = ['master_file' => (new ImportMasterRequest)->rules()['master_file']];
        $file = UploadedFile::fake()->create('master.xlsx', $kilobytes);

        return Validator::make(['master_file' => $file], $rules)->errors()->has('master_file');
    }
}
