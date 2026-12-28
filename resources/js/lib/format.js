const formatters = new Map();

function formatter(min, max) {
    const key = `${min}:${max}`;

    if (!formatters.has(key)) {
        formatters.set(key, new Intl.NumberFormat('id-ID', { minimumFractionDigits: min, maximumFractionDigits: max }));
    }

    return formatters.get(key);
}

/** Format angka gaya Indonesia (1.000.000 / 0,39). Nilai kosong → "—". */
export function formatNumber(value, { min = 0, max = 2 } = {}) {
    if (value === null || value === undefined || value === '' || Number.isNaN(Number(value))) {
        return '—';
    }

    return formatter(min, max).format(Number(value));
}

export const formatInt = (value) => formatNumber(value, { min: 0, max: 0 });

export const formatDecimal = (value, digits = 2) => formatNumber(value, { min: digits, max: digits });

/** Format mata uang Rupiah gaya Indonesia (Rp 1.250.000). Nilai kosong → "—". */
export function formatRupiah(value, { decimals = 0 } = {}) {
    if (value === null || value === undefined || value === '' || Number.isNaN(Number(value))) {
        return '—';
    }

    const num = Number(value);
    const sign = num < 0 ? '-' : '';

    return `${sign}Rp ${formatter(decimals, decimals).format(Math.abs(num))}`;
}

/** Format Rupiah ringkas untuk sumbu grafik & label sempit (Rp 12,5 jt / Rp 1,2 M). */
export function formatRupiahCompact(value) {
    if (value === null || value === undefined || value === '' || Number.isNaN(Number(value))) {
        return '—';
    }

    const num = Number(value);
    const abs = Math.abs(num);
    const sign = num < 0 ? '-' : '';
    const short = (val, maxDec = 1) => Number(val.toFixed(maxDec)).toString().replace('.', ',');

    if (abs >= 1_000_000_000_000) return `${sign}Rp ${short(abs / 1_000_000_000_000)} T`;
    if (abs >= 1_000_000_000) return `${sign}Rp ${short(abs / 1_000_000_000)} M`;
    if (abs >= 1_000_000) return `${sign}Rp ${short(abs / 1_000_000, abs >= 100_000_000 ? 0 : 1)} jt`;
    if (abs >= 1_000) return `${sign}Rp ${short(abs / 1_000, abs >= 100_000 ? 0 : 1)} rb`;

    return `${sign}Rp ${formatter(0, 0).format(abs)}`;
}

export function formatSigned(value) {
    const number = Number(value);

    return number > 0 ? `+${formatInt(number)}` : formatInt(number);
}

export function formatMonth(isoDate, fallback = '—') {
    if (!isoDate) {
        return fallback;
    }

    const date = new Date(`${isoDate}T00:00:00`);

    return Number.isNaN(date.getTime())
        ? fallback
        : date.toLocaleDateString('id-ID', { month: 'short', year: '2-digit' });
}

/** Label 5 bulan forecast dari baris 2 Excel; fallback "Bln 1..5". */
export function monthLabels(months) {
    return Array.from({ length: 5 }, (_, index) => formatMonth(months?.[index], `Bln ${index + 1}`));
}

export function percent(part, total) {
    return total > 0 ? Math.round((part / total) * 100) : 0;
}

/** Tanggal lokal format YYYY-MM-DD (untuk input type="date"). */
export function toDateInput(date) {
    return date.toLocaleDateString('sv-SE');
}

export function daysAgo(days) {
    const date = new Date();
    date.setDate(date.getDate() - days);

    return toDateInput(date);
}