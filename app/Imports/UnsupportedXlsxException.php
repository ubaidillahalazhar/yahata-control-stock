<?php

namespace App\Imports;

use RuntimeException;

/** File .xlsx memakai fitur yang tidak ditangani XlsxSheetStreamReader → pakai pembaca PhpSpreadsheet. */
final class UnsupportedXlsxException extends RuntimeException {}
