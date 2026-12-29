<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\IndonesianMessages;
use Illuminate\Foundation\Http\FormRequest;

class UploadUsageImportRequest extends FormRequest
{
    use IndonesianMessages;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'usage_file' => ['required', 'file', 'extensions:xlsx,xls', 'max:10240'],
            // Pemakaian sebelum tanggal ini diabaikan; tidak boleh tanggal yang akan datang.
            'start_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ];
    }

    public function attributes(): array
    {
        return ['usage_file' => 'File Production Report', 'start_date' => 'Mulai tanggal'];
    }
}
