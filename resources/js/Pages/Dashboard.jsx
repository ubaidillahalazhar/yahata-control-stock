import { Link, router } from '@inertiajs/react';
import {
    ArrowLeftRight,
    Boxes,
    Download,
    FileWarning,
    Gauge,
    Hourglass,
    ShieldCheck,
    TriangleAlert,
} from 'lucide-react';
import { useMemo } from 'react';
import KpiCard from '@/Components/KpiCard';
import { Button } from '@/Components/ui';
import AppLayout from '@/Layouts/AppLayout';
import { formatInt, monthLabels, percent } from '@/lib/format';
import { LIFE_TONES } from '@/lib/life';

export default function Dashboard({ tools, racks, forecastMonths, lastUpdatedAt, importIssues }) {
    const kpi = useMemo(
        () =>
            tools.reduce(
                (acc, tool) => {
                    acc.total += 1;
                    acc[tool.status_info === 'ORDER' ? 'order' : 'secure'] += 1;
                    acc.shortage += tool.shortage_qty;
                    acc.lifeRed += tool.life_level === 'red' ? 1 : 0;
                    acc.lifeYellow += tool.life_level === 'yellow' ? 1 : 0;
                    acc.urgent += tool.status_info === 'ORDER' && tool.life_status === 'ORDER' ? 1 : 0;
                    acc.lifeTracked += tool.life_tracked ? 1 : 0;

                    return acc;
                },
                { total: 0, order: 0, secure: 0, shortage: 0, lifeRed: 0, lifeYellow: 0, urgent: 0, lifeTracked: 0 },
            ),
        [tools],
    );

    const months = useMemo(() => monthLabels(forecastMonths), [forecastMonths]);

    return (
        <AppLayout
            title="Live Stock Control Dashboard"
            subtitle={`Forecast ${months[0]} – ${months[4]} (rata-rata bulan ke-1 s.d. ke-5)${lastUpdatedAt ? ` · Master diperbarui ${lastUpdatedAt}` : ''}`}
            actions={
                <>
                    <Button as="a" href="/sync/control-stock-export" variant="outline" size="sm" className="min-h-10 sm:min-h-0">
                        <Download className="size-4" /> Export Excel
                    </Button>
                    <Button as={Link} href="/tool-usages" variant="outline" size="sm" className="min-h-10 sm:min-h-0">
                        <Gauge className="size-4" /> Input Pemakaian
                    </Button>
                    <Button as={Link} href="/transactions/create" size="sm" className="min-h-10 sm:min-h-0">
                        <ArrowLeftRight className="size-4" /> Transaksi IN / OUT
                    </Button>
                </>
            }
        >
            <section className="grid grid-cols-1 gap-3 sm:grid-cols-2 sm:gap-4 xl:grid-cols-4">
                <KpiCard
                    icon={Boxes}
                    tone="blue"
                    label="Total Item Tooling"
                    value={formatInt(kpi.total)}
                    hint={`${racks.length} lokasi rak`}
                    onClick={() => router.visit('/control-stock')}
                />
                <KpiCard
                    icon={TriangleAlert}
                    tone="red"
                    label="Stok ORDER"
                    value={formatInt(kpi.order)}
                    hint={`${percent(kpi.order, kpi.total)}% item · kurang ${formatInt(kpi.shortage)} pcs ke Min`}
                    onClick={() => router.visit('/control-stock?status=ORDER')}
                />
                <KpiCard
                    icon={ShieldCheck}
                    tone="emerald"
                    label="Stok SECURE"
                    value={formatInt(kpi.secure)}
                    hint={`${percent(kpi.secure, kpi.total)}% item`}
                    onClick={() => router.visit('/control-stock?status=SECURE')}
                />
                <KpiCard
                    icon={FileWarning}
                    tone={importIssues.total > 0 ? 'red' : 'emerald'}
                    label="Excel Belum Lengkap"
                    value={formatInt(importIssues.total)}
                    hint={
                        importIssues.total > 0
                            ? `${formatInt(importIssues.new)} tool belum masuk · ${formatInt(importIssues.update)} update ditahan`
                            : 'Semua baris import terakhir lengkap'
                    }
                    onClick={() => router.visit('/import-issues')}
                />
                <KpiCard
                    icon={Gauge}
                    tone="red"
                    label={`Life ${LIFE_TONES.red.range} (ORDER)`}
                    value={formatInt(kpi.lifeRed)}
                    hint={`${formatInt(kpi.urgent)} item juga Stok ORDER`}
                    onClick={() => router.visit('/control-stock?life=red')}
                />
                <KpiCard
                    icon={Hourglass}
                    tone="amber"
                    label={`Life ${LIFE_TONES.yellow.range}`}
                    value={formatInt(kpi.lifeYellow)}
                    hint={`Life dilacak: ${formatInt(kpi.lifeTracked)} dari ${formatInt(kpi.total)} tool`}
                    onClick={() => router.visit('/control-stock?life=yellow')}
                />
            </section>
        </AppLayout>
    );
}