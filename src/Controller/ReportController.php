<?php

namespace App\Controller;

use App\Service\OrderService;
use App\Service\ReportService;
use Doctrine\DBAL\Connection;
use Dompdf\Dompdf;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpWord\PhpWord;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/reports', name: 'reports_')]
class ReportController extends AbstractController
{
    /* ─────────────────────────────────────────────
       ORDERS REPORT
    ───────────────────────────────────────────── */
    #[Route('/orders', name: 'orders', methods: ['GET'])]
    public function orders(Request $request, ReportService $reportService): Response
    {
        $filters = $this->filters($request);
        $report = $reportService->buildReport($filters);
        $format = (string) $request->query->get('format', 'html');

        if ($format === 'pdf') {
            return $this->ordersPdf($report, $filters);
        }
        if ($format === 'xlsx') {
            return $this->ordersXlsx($report, $filters);
        }
        if ($format === 'docx') {
            return $this->ordersDocx($report, $filters);
        }
        if ($format === 'html_download') {
            return $this->ordersHtmlDownload($report, $filters);
        }

        return $this->render('reports/orders.html.twig', [
            'filters' => $filters,
            'report' => $report,
            'statuses' => OrderService::STATUSES,
            'event_types' => OrderService::EVENT_TYPES,
            'active_report' => 'orders',
        ]);
    }

    /* ─────────────────────────────────────────────
       PROFITABILITY REPORT
    ───────────────────────────────────────────── */
    #[Route('/profitability', name: 'profitability', methods: ['GET'])]
    public function profitability(Request $request, ReportService $reportService, Connection $connection): Response
    {
        $filters = $this->profitabilityFilters($request);

        if ($filters['manager_id'] !== '') {
            $managerRow = $connection->fetchAssociative(
                'SELECT manager_full_name FROM manager WHERE manager_id = :id',
                ['id' => (int) $filters['manager_id']]
            );
            $filters['manager_name'] = $managerRow ? $managerRow['manager_full_name'] : '';
        } else {
            $filters['manager_name'] = '';
        }

        $report = $reportService->buildProfitabilityReport($filters);
        $format = (string) $request->query->get('format', 'html');

        if ($format === 'pdf') {
            return $this->profitabilityPdf($report, $filters);
        }
        if ($format === 'xlsx') {
            return $this->profitabilityXlsx($report, $filters);
        }
        if ($format === 'docx') {
            return $this->profitabilityDocx($report, $filters);
        }
        if ($format === 'html_download') {
            return $this->profitabilityHtmlDownload($report, $filters);
        }

        return $this->render('reports/profitability.html.twig', [
            'filters' => $filters,
            'report' => $report,
            'total_overall_profit' => $report['total_profit'],
            'total_sold' => $report['total_sold'],
            'managers' => $connection->fetchAllAssociative('SELECT manager_id, manager_full_name FROM manager ORDER BY manager_full_name'),
            'price_categories' => $connection->fetchFirstColumn("SELECT DISTINCT price_category FROM dish WHERE price_category IS NOT NULL ORDER BY price_category"),
            'active_report' => 'profitability',
        ]);
    }

    /* ─────────────────────────────────────────────
       WAREHOUSE REPORT
    ───────────────────────────────────────────── */
    #[Route('/warehouse', name: 'warehouse', methods: ['GET'])]
    public function warehouse(Request $request, ReportService $reportService, Connection $connection): Response
    {
        $filters = $this->warehouseFilters($request);
        $report = $reportService->buildWarehouseReport($filters);
        $format = (string) $request->query->get('format', 'html');

        if ($format === 'pdf') {
            return $this->warehousePdf($report, $filters);
        }
        if ($format === 'xlsx') {
            return $this->warehouseXlsx($report, $filters);
        }
        if ($format === 'docx') {
            return $this->warehouseDocx($report, $filters);
        }
        if ($format === 'html_download') {
            return $this->warehouseHtmlDownload($report, $filters);
        }

        return $this->render('reports/warehouse.html.twig', [
            'report' => $report,
            'filters' => $filters,
            'suppliers' => $connection->fetchAllAssociative('SELECT supplier_id, supplier_name FROM supplier ORDER BY supplier_name'),
            'active_report' => 'warehouse',
        ]);
    }

    /* ─────────────────────────────────────────────
       API ENDPOINTS FOR REAL-TIME DASHBOARDS
    ───────────────────────────────────────────── */
    #[Route('/api/orders-chart-data', name: 'orders_chart_data', methods: ['GET'])]
    public function ordersChartData(Request $request, ReportService $reportService): Response
    {
        $filters = $this->filters($request);
        $report = $reportService->buildReport($filters);

        return $this->json([
            'stats' => [
                'orders_count' => $report['total_count'],
                'total_revenue' => $report['total_revenue'],
                'total_prepayment' => $report['total_prepayment'],
                'to_pay' => $report['total_revenue'] - $report['total_prepayment'],
            ],
            'by_type' => array_map(fn ($r) => [
                'event_type' => $r['event_type'],
                'revenue' => (float) $r['revenue'],
                'orders_count' => (int) $r['orders_count'],
            ], $report['by_type']),
            'by_status' => array_map(fn ($r) => [
                'status' => $r['status'],
                'count' => (int) $r['orders_count'],
                'revenue' => (float) $r['revenue'],
            ], $report['by_status']),
            'monthly_trend' => array_map(fn ($r) => [
                'month' => $r['month'],
                'revenue_done' => (float) $r['revenue_done'],
                'revenue_total' => (float) $r['revenue_total'],
            ], $report['monthly_trend']),
        ]);
    }

    #[Route('/api/warehouse-chart-data', name: 'warehouse_chart_data', methods: ['GET'])]
    public function warehouseChartData(Request $request, ReportService $reportService): Response
    {
        $filters = $this->warehouseFilters($request);
        $report = $reportService->buildWarehouseReport($filters);

        return $this->json([
            'stats' => [
                'products_count' => $report['products_count'],
                'low_count' => $report['low_count'],
                'ok_count' => $report['ok_count'],
                'total_quantity' => $report['total_quantity'],
                'pending_requests' => $report['pending_requests'],
            ],
            'stock_status' => ['low' => $report['low_count'], 'ok' => $report['ok_count']],
            'by_supplier' => array_map(fn ($r) => [
                'supplier_name' => $r['supplier_name'],
                'total_products' => (float) $r['total_products'],
                'requests_count' => (int) $r['requests_count'],
            ], $report['by_supplier']),
            'stock_levels' => array_map(fn ($r) => [
                'product_name' => $r['product_name'],
                'quantity' => (float) $r['quantity'],
                'min_quantity' => (float) $r['min_quantity'],
                'is_low' => $r['is_low'],
            ], $report['stock']),
        ]);
    }

    #[Route('/api/profitability-chart-data', name: 'profitability_chart_data', methods: ['GET'])]
    public function profitabilityChartData(Request $request, ReportService $reportService): Response
    {
        $filters = $this->profitabilityFilters($request);
        $report = $reportService->buildProfitabilityReport($filters);

        return $this->json([
            'stats' => [
                'items_count' => count($report['items']),
                'total_sold' => $report['total_sold'],
                'total_profit' => $report['total_profit'],
            ],
            'top_dishes' => array_map(fn ($r) => [
                'dish_name' => $r['dish_name'],
                'total_profit' => (float) $r['total_profit'],
                'profit' => (float) $r['profit'],
            ], $report['top_dishes']),
            'by_category' => $report['by_category'],
        ]);
    }

    /* ─────────────────────────────────────────────
       FILTER HELPERS
    ───────────────────────────────────────────── */
    private function filters(Request $request): array
    {
        return [
            'date_from' => (string) $request->query->get('date_from', date('Y-m-01')),
            'date_to' => (string) $request->query->get('date_to', date('Y-m-d')),
            'status' => (string) $request->query->get('status', ''),
            'event_type' => (string) $request->query->get('event_type', ''),
        ];
    }

    private function warehouseFilters(Request $request): array
    {
        return [
            'q' => trim((string) $request->query->get('q', '')),
            'low' => (string) $request->query->get('low', ''),
            'status' => (string) $request->query->get('status', ''),
            'date_from' => (string) $request->query->get('date_from', ''),
            'date_to' => (string) $request->query->get('date_to', ''),
            'supplier_id' => (string) $request->query->get('supplier_id', ''),
        ];
    }

    private function profitabilityFilters(Request $request): array
    {
        return [
            'date_from' => (string) $request->query->get('date_from', date('Y-m-01')),
            'date_to' => (string) $request->query->get('date_to', date('Y-m-d')),
            'manager_id' => (string) $request->query->get('manager_id', ''),
            'price_category' => (string) $request->query->get('price_category', ''),
            'only_sold' => (string) $request->query->get('only_sold', ''),
        ];
    }

    /* ═════════════════════════════════════════════
       ORDERS — EXPORT METHODS
    ═════════════════════════════════════════════ */
    private function ordersPdf(array $report, array $filters): Response
    {
        $html = $this->renderView('reports/orders_pdf.html.twig', ['filters' => $filters, 'report' => $report]);
        $dompdf = new Dompdf(['defaultFont' => 'DejaVu Sans']);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        return new Response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="orders-report.pdf"',
        ]);
    }

    private function ordersHtmlDownload(array $report, array $filters): Response
    {
        $html = $this->renderView('reports/orders_download.html.twig', ['filters' => $filters, 'report' => $report]);

        return new Response($html, 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="orders-report.html"',
        ]);
    }

    private function ordersXlsx(array $report, array $filters): StreamedResponse
    {
        $spreadsheet = new Spreadsheet();

        // Sheet 1: Summary + orders
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Заказы');

        // Header section
        $sheet->fromArray(['АНАЛИТИЧЕСКИЙ ОТЧЕТ ПО ЗАКАЗАМ'], null, 'A1');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->mergeCells('A1:H1');
        $sheet->fromArray(['Период: '.$filters['date_from'].' — '.$filters['date_to'].' | Статус: '.($filters['status'] ?: 'Все').' | Тип: '.($filters['event_type'] ?: 'Все')], null, 'A2');
        $sheet->mergeCells('A2:H2');

        // Key metrics
        $sheet->fromArray(['Ключевые показатели', '', '', '', '', '', '', ''], null, 'A4');
        $sheet->getStyle('A4')->getFont()->setBold(true)->setSize(12);
        $sheet->fromArray(['Показатель', 'Значение'], null, 'A5');
        $sheet->getStyle('A5:B5')->getFont()->setBold(true);
        $sheet->fromArray(['Общее количество заказов', $report['total_count']], null, 'A6');
        $sheet->fromArray(['Совокупная выручка', number_format($report['total_revenue'], 2, ',', ' ').' руб.'], null, 'A7');
        $sheet->fromArray(['Полученная предоплата', number_format($report['total_prepayment'], 2, ',', ' ').' руб.'], null, 'A8');
        $sheet->fromArray(['Дебиторская задолженность', number_format($report['total_revenue'] - $report['total_prepayment'], 2, ',', ' ').' руб.'], null, 'A9');
        $prepayPct = $report['total_revenue'] > 0 ? round($report['total_prepayment'] / $report['total_revenue'] * 100, 1) : 0;
        $sheet->fromArray(['Коэффициент предоплаты', $prepayPct.'%'], null, 'A10');

        // Orders detail
        $sheet->fromArray(['Дата', 'Клиент', 'Менеджер', 'Тип мероприятия', 'Статус', 'Стоимость, руб.', 'Предоплата, руб.', 'Оплачен'], null, 'A12');
        $sheet->getStyle('A12:H12')->getFont()->setBold(true);

        $rowNumber = 13;
        foreach ($report['orders'] as $order) {
            $sheet->fromArray([
                $order['event_date'],
                $order['client_full_name'],
                $order['manager_full_name'],
                $order['event_type'],
                $order['status'],
                (float) $order['total_cost'],
                (float) $order['prepayment_amount'],
                $order['is_fully_paid'] ? 'Да' : 'Нет',
            ], null, 'A'.$rowNumber);
            $rowNumber++;
        }
        $sheet->fromArray(['Итого', '', '', '', '', (float) $report['total_revenue'], (float) $report['total_prepayment'], ''], null, 'A'.$rowNumber);
        $sheet->getStyle('A'.$rowNumber.':H'.$rowNumber)->getFont()->setBold(true);

        // Sheet 2: Revenue by type
        $typeSheet = $spreadsheet->createSheet();
        $typeSheet->setTitle('Выручка по типам');
        $typeSheet->fromArray(['Анализ выручки по типам мероприятий'], null, 'A1');
        $typeSheet->getStyle('A1')->getFont()->setBold(true)->setSize(12);
        $typeSheet->mergeCells('A1:D1');
        $typeSheet->fromArray(['Тип мероприятия', 'Количество заказов', 'Выручка, руб.', 'Доля в выручке, %'], null, 'A3');
        $typeSheet->getStyle('A3:D3')->getFont()->setBold(true);
        $tRow = 4;
        foreach ($report['by_type'] as $row) {
            $share = $report['total_revenue'] > 0 ? round((float) $row['revenue'] / $report['total_revenue'] * 100, 1) : 0;
            $typeSheet->fromArray([$row['event_type'], (int) $row['orders_count'], (float) $row['revenue'], $share], null, 'A'.$tRow);
            $tRow++;
        }
        $typeSheet->fromArray(['Итого', $report['total_count'], (float) $report['total_revenue'], '100%'], null, 'A'.$tRow);
        $typeSheet->getStyle('A'.$tRow.':D'.$tRow)->getFont()->setBold(true);

        // Sheet 3: Status distribution
        $statusSheet = $spreadsheet->createSheet();
        $statusSheet->setTitle('По статусам');
        $statusSheet->fromArray(['Распределение заказов по статусам'], null, 'A1');
        $statusSheet->getStyle('A1')->getFont()->setBold(true)->setSize(12);
        $statusSheet->mergeCells('A1:D1');
        $statusSheet->fromArray(['Статус', 'Количество', 'Выручка, руб.', 'Доля, %'], null, 'A3');
        $statusSheet->getStyle('A3:D3')->getFont()->setBold(true);
        $sRow = 4;
        foreach ($report['by_status'] as $row) {
            $share = $report['total_count'] > 0 ? round((int) $row['orders_count'] / $report['total_count'] * 100, 1) : 0;
            $statusSheet->fromArray([$row['status'], (int) $row['orders_count'], (float) $row['revenue'], $share], null, 'A'.$sRow);
            $sRow++;
        }

        // Sheet 4: Monthly trend
        if (count($report['monthly_trend']) > 0) {
            $trendSheet = $spreadsheet->createSheet();
            $trendSheet->setTitle('Динамика по месяцам');
            $trendSheet->fromArray(['Динамика выручки по месяцам'], null, 'A1');
            $trendSheet->getStyle('A1')->getFont()->setBold(true)->setSize(12);
            $trendSheet->mergeCells('A1:D1');
            $trendSheet->fromArray(['Месяц', 'Выполнено, руб.', 'Общая, руб.', 'Коэффициент выполнения, %'], null, 'A3');
            $trendSheet->getStyle('A3:D3')->getFont()->setBold(true);
            $tRow = 4;
            foreach ($report['monthly_trend'] as $row) {
                $completionRate = (float) $row['revenue_total'] > 0 ? round((float) $row['revenue_done'] / (float) $row['revenue_total'] * 100, 1) : 0;
                $trendSheet->fromArray([$row['month'], (float) $row['revenue_done'], (float) $row['revenue_total'], $completionRate], null, 'A'.$tRow);
                $tRow++;
            }
            foreach (range('A', 'D') as $column) {
                $trendSheet->getColumnDimension($column)->setAutoSize(true);
            }
        }

        foreach (range('A', 'H') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }
        foreach (range('A', 'D') as $column) {
            $typeSheet->getColumnDimension($column)->setAutoSize(true);
            $statusSheet->getColumnDimension($column)->setAutoSize(true);
        }

        return new StreamedResponse(static function () use ($spreadsheet): void {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="orders-report.xlsx"',
        ]);
    }

    private function ordersDocx(array $report, array $filters): Response
    {
        $phpWord = new PhpWord();
        $section = $phpWord->addSection(['orientation' => 'landscape']);

        $section->addTitle('Аналитический отчет по заказам', 1);
        $section->addText('Период: '.$filters['date_from'].' — '.$filters['date_to']
            .'. Статус: '.($filters['status'] ?: 'Все')
            .'. Тип мероприятия: '.($filters['event_type'] ?: 'Все'));

        // Введение
        $section->addTitle('1. Введение', 2);
        $section->addText('Настоящий аналитический отчет содержит комплексную оценку заказной деятельности организации за указанный период. Отчет подготовлен с целью выявления ключевых тенденций динамики выручки, анализа структуры заказов по типам мероприятий и статусам исполнения, а также оценки эффективности платежной дисциплины клиентов. Результаты анализа предназначены для принятия управленческих решений в области коммерческой стратегии, оптимизации портфеля услуг и повышения финансовой дисциплины.');
        $section->addText('Методология исследования основана на агрегации данных из учетной системы организации, включающей информацию о статусах заказов, объемах выручки, предоплатах и категоризации мероприятий. Для оценки финансовой устойчивости заказного портфеля применяются коэффициенты предоплаты, доли дебиторской задолженности и коэффициенты выполнения заказов.');

        // Ключевые показатели
        $section->addTitle('2. Ключевые показатели', 2);
        $summaryTable = $section->addTable(['borderSize' => 1, 'cellMargin' => 80]);
        $summaryTable->addRow();
        $summaryTable->addCell(5000, ['bgColor' => 'eef2f7'])->addText('Показатель', ['bold' => true]);
        $summaryTable->addCell(4000, ['bgColor' => 'eef2f7'])->addText('Значение', ['bold' => true]);
        $summaryTable->addRow();
        $summaryTable->addCell(5000)->addText('Общее количество заказов');
        $summaryTable->addCell(4000)->addText((string) $report['total_count']);
        $summaryTable->addRow();
        $summaryTable->addCell(5000)->addText('Совокупная выручка');
        $summaryTable->addCell(4000)->addText(number_format($report['total_revenue'], 2, ',', ' ').' руб.');
        $summaryTable->addRow();
        $summaryTable->addCell(5000)->addText('Полученная предоплата');
        $summaryTable->addCell(4000)->addText(number_format($report['total_prepayment'], 2, ',', ' ').' руб.');
        $summaryTable->addRow();
        $summaryTable->addCell(5000)->addText('Дебиторская задолженность (к оплате)');
        $summaryTable->addCell(4000)->addText(number_format($report['total_revenue'] - $report['total_prepayment'], 2, ',', ' ').' руб.');
        $prepayPct = $report['total_revenue'] > 0 ? round($report['total_prepayment'] / $report['total_revenue'] * 100, 1) : 0;
        $summaryTable->addRow();
        $summaryTable->addCell(5000)->addText('Коэффициент предоплаты');
        $summaryTable->addCell(4000)->addText($prepayPct.'%');

        // Анализ по типам
        $section->addTextBreak(1);
        $section->addTitle('3. Анализ выручки по типам мероприятий', 2);
        $section->addText('Структура выручки по типам мероприятий позволяет определить наиболее коммерчески привлекательные направления деятельности и выявить сегменты, требующие дополнительного маркетингового и коммерческого стимулирования.');
        $typeTable = $section->addTable(['borderSize' => 1, 'cellMargin' => 80]);
        $typeTable->addRow();
        $typeTable->addCell(3500, ['bgColor' => 'eef2f7'])->addText('Тип мероприятия', ['bold' => true]);
        $typeTable->addCell(2000, ['bgColor' => 'eef2f7'])->addText('Заказов', ['bold' => true]);
        $typeTable->addCell(2500, ['bgColor' => 'eef2f7'])->addText('Выручка', ['bold' => true]);
        $typeTable->addCell(2000, ['bgColor' => 'eef2f7'])->addText('Доля, %', ['bold' => true]);
        foreach ($report['by_type'] as $row) {
            $share = $report['total_revenue'] > 0 ? round((float) $row['revenue'] / $report['total_revenue'] * 100, 1) : 0;
            $typeTable->addRow();
            $typeTable->addCell(3500)->addText($row['event_type']);
            $typeTable->addCell(2000)->addText((string) $row['orders_count']);
            $typeTable->addCell(2500)->addText(number_format((float) $row['revenue'], 2, ',', ' ').' руб.');
            $typeTable->addCell(2000)->addText($share.'%');
        }

        // Статусное распределение
        $section->addTextBreak(1);
        $section->addTitle('4. Распределение по статусам', 2);
        $section->addText('Анализ статусного распределения заказов отражает операционную эффективность процессов исполнения и уровень конверсии заказного портфеля. Высокая доля выполненных заказов свидетельствует о надежности операционных процессов, тогда как значительная доля отмененных заказов может указывать на системные проблемы в клиентском сервисе или ценообразовании.');
        $statusTable = $section->addTable(['borderSize' => 1, 'cellMargin' => 80]);
        $statusTable->addRow();
        $statusTable->addCell(3500, ['bgColor' => 'eef2f7'])->addText('Статус', ['bold' => true]);
        $statusTable->addCell(2000, ['bgColor' => 'eef2f7'])->addText('Количество', ['bold' => true]);
        $statusTable->addCell(2500, ['bgColor' => 'eef2f7'])->addText('Выручка', ['bold' => true]);
        $statusTable->addCell(2000, ['bgColor' => 'eef2f7'])->addText('Доля, %', ['bold' => true]);
        foreach ($report['by_status'] as $row) {
            $share = $report['total_count'] > 0 ? round((int) $row['orders_count'] / $report['total_count'] * 100, 1) : 0;
            $statusTable->addRow();
            $statusTable->addCell(3500)->addText($row['status']);
            $statusTable->addCell(2000)->addText((string) $row['orders_count']);
            $statusTable->addCell(2500)->addText(number_format((float) $row['revenue'], 2, ',', ' ').' руб.');
            $statusTable->addCell(2000)->addText($share.'%');
        }

        // Динамика по месяцам
        if (count($report['monthly_trend']) > 0) {
            $section->addTextBreak(1);
            $section->addTitle('5. Динамика выручки по месяцам', 2);
            $section->addText('Помесячная динамика выручки позволяет выявить сезонные закономерности, оценить тренды роста или снижения деловой активности, а также сопоставить планируемую (общую) и фактическую (выполненную) выручку для оценки качества прогнозирования и конверсии заказов.');
            $trendTable = $section->addTable(['borderSize' => 1, 'cellMargin' => 80]);
            $trendTable->addRow();
            $trendTable->addCell(2500, ['bgColor' => 'eef2f7'])->addText('Месяц', ['bold' => true]);
            $trendTable->addCell(2500, ['bgColor' => 'eef2f7'])->addText('Выполнено', ['bold' => true]);
            $trendTable->addCell(2500, ['bgColor' => 'eef2f7'])->addText('Общая', ['bold' => true]);
            $trendTable->addCell(2500, ['bgColor' => 'eef2f7'])->addText('Коэфф. выполнения', ['bold' => true]);
            foreach ($report['monthly_trend'] as $row) {
                $completionRate = (float) $row['revenue_total'] > 0 ? round((float) $row['revenue_done'] / (float) $row['revenue_total'] * 100, 1) : 0;
                $trendTable->addRow();
                $trendTable->addCell(2500)->addText($row['month']);
                $trendTable->addCell(2500)->addText(number_format((float) $row['revenue_done'], 2, ',', ' ').' руб.');
                $trendTable->addCell(2500)->addText(number_format((float) $row['revenue_total'], 2, ',', ' ').' руб.');
                $trendTable->addCell(2500)->addText($completionRate.'%');
            }
        }

        // SWOT-анализ
        $section->addTextBreak(1);
        $section->addTitle('6. Оценка сильных и слабых сторон', 2);
        $section->addText('Сильные стороны:', ['bold' => true]);
        $section->addListItem('Наличие диверсифицированного портфеля мероприятий, снижающего зависимость от одного сегмента');
        $section->addListItem('Система предоплат обеспечивает минимальный уровень финансового риска и платежную дисциплину клиентов');
        if ($prepayPct >= 50) {
            $section->addListItem('Коэффициент предоплаты составляет '.$prepayPct.'%, что свидетельствует о высокой финансовой дисциплине клиентов');
        }
        $section->addText('Слабые стороны и зоны риска:', ['bold' => true]);
        $debtPct = $report['total_revenue'] > 0 ? round(($report['total_revenue'] - $report['total_prepayment']) / $report['total_revenue'] * 100, 1) : 0;
        $section->addListItem('Дебиторская задолженность составляет '.$debtPct.'% от совокупной выручки, что требует усиления работы по взысканию');
        $cancelledOrders = array_filter($report['by_status'], fn($r) => $r['status'] === 'Отменен');
        if (count($cancelledOrders) > 0) {
            $section->addListItem('Наличие отмененных заказов указывает на потенциальные проблемы в клиентском сервисе или ценообразовании');
        }
        $section->addListItem('Необходимость мониторинга конверсии заказов из статуса "В обработке" в "Выполнен" для предотвращения кассовых разрывов');

        // Заключение
        $section->addTextBreak(1);
        $section->addTitle('7. Заключение и рекомендации', 2);
        $section->addText('По результатам проведенного анализа рекомендуется: усилить контроль за динамикой дебиторской задолженности и внедрить систему автоматических напоминаний о платежах; провести детальный анализ причин отмены заказов для минимизации потерь выручки; рассмотреть возможность внедрения дифференцированных условий предоплаты в зависимости от типа мероприятия и стоимости заказа; расширить маркетинговую активность в наиболее маржинальных сегментах мероприятий с целью увеличения доли высокодоходных заказов.');

        // Детализация заказов
        $section->addTextBreak(1);
        $section->addTitle('Приложение. Детализация заказов', 2);
        $ordersTable = $section->addTable(['borderSize' => 1, 'cellMargin' => 80]);
        $ordersTable->addRow();
        foreach (['Дата', 'Клиент', 'Менеджер', 'Тип', 'Статус', 'Стоимость', 'Предоплата'] as $col) {
            $ordersTable->addCell(2000, ['bgColor' => 'eef2f7'])->addText($col, ['bold' => true]);
        }
        foreach ($report['orders'] as $order) {
            $ordersTable->addRow();
            $ordersTable->addCell(2000)->addText($order['event_date']);
            $ordersTable->addCell(2000)->addText($order['client_full_name']);
            $ordersTable->addCell(2000)->addText($order['manager_full_name']);
            $ordersTable->addCell(2000)->addText($order['event_type']);
            $ordersTable->addCell(2000)->addText($order['status']);
            $ordersTable->addCell(2000)->addText(number_format((float) $order['total_cost'], 2, ',', ' '));
            $ordersTable->addCell(2000)->addText(number_format((float) $order['prepayment_amount'], 2, ',', ' '));
        }

        return $this->streamDocx($phpWord, 'orders-report.docx');
    }

    /* ═════════════════════════════════════════════
       WAREHOUSE — EXPORT METHODS
    ═════════════════════════════════════════════ */
    private function warehousePdf(array $report, array $filters): Response
    {
        $html = $this->renderView('reports/warehouse_pdf.html.twig', ['report' => $report, 'filters' => $filters]);
        $dompdf = new Dompdf(['defaultFont' => 'DejaVu Sans']);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        return new Response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="warehouse-report.pdf"',
        ]);
    }

    private function warehouseHtmlDownload(array $report, array $filters): Response
    {
        $html = $this->renderView('reports/warehouse_download.html.twig', ['report' => $report, 'filters' => $filters]);

        return new Response($html, 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="warehouse-report.html"',
        ]);
    }

    private function warehouseXlsx(array $report, array $filters): StreamedResponse
    {
        $spreadsheet = new Spreadsheet();

        // Sheet 1: Summary + stock
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Склад');

        $sheet->fromArray(['АНАЛИТИЧЕСКИЙ ОТЧЕТ ПО СКЛАДУ И ПОСТАВКАМ'], null, 'A1');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->mergeCells('A1:E1');
        $filterDesc = 'Продукт: '.($filters['q'] ?: 'Все').', Остатки: '.($filters['low'] === '1' ? 'только низкие' : 'все').', Статус заявок: '.($filters['status'] ?: 'Все');
        $sheet->fromArray([$filterDesc], null, 'A2');
        $sheet->mergeCells('A2:E2');

        // Key metrics
        $sheet->fromArray(['Ключевые показатели', ''], null, 'A4');
        $sheet->getStyle('A4')->getFont()->setBold(true)->setSize(12);
        $sheet->fromArray(['Показатель', 'Значение'], null, 'A5');
        $sheet->getStyle('A5:B5')->getFont()->setBold(true);
        $sheet->fromArray(['Количество позиций на складе', $report['products_count']], null, 'A6');
        $sheet->fromArray(['Позиции с низким остатком', $report['low_count']], null, 'A7');
        $sheet->fromArray(['Общий объем запасов', number_format($report['total_quantity'], 2, ',', ' ')], null, 'A8');
        $sheet->fromArray(['Заявок в пути', $report['pending_requests']], null, 'A9');
        $lowPct = $report['products_count'] > 0 ? round($report['low_count'] / $report['products_count'] * 100, 1) : 0;
        $sheet->fromArray(['Доля дефицитных позиций', $lowPct.'%'], null, 'A10');

        // Stock detail
        $sheet->fromArray(['Продукт', 'Остаток', 'Минимум', 'Последнее пополнение', 'Состояние'], null, 'A12');
        $sheet->getStyle('A12:E12')->getFont()->setBold(true);
        $rowNumber = 13;
        foreach ($report['stock'] as $item) {
            $sheet->fromArray([
                $item['product_name'],
                (float) $item['quantity'],
                (float) $item['min_quantity'],
                $item['last_restock_date'],
                $item['is_low'] ? 'Требуется пополнение' : 'Достаточно',
            ], null, 'A'.$rowNumber);
            $rowNumber++;
        }
        $sheet->fromArray(['Итого', (float) $report['total_quantity'], '', '', 'Дефицитных: '.$report['low_count']], null, 'A'.$rowNumber);
        $sheet->getStyle('A'.$rowNumber.':E'.$rowNumber)->getFont()->setBold(true);

        // Sheet 2: Requests
        $requestsSheet = $spreadsheet->createSheet();
        $requestsSheet->setTitle('Поставки');
        $requestsSheet->fromArray(['Журнал заявок поставщикам'], null, 'A1');
        $requestsSheet->getStyle('A1')->getFont()->setBold(true)->setSize(12);
        $requestsSheet->mergeCells('A1:E1');
        $requestsSheet->fromArray(['Дата', 'Поставщик', 'Менеджер', 'Состав', 'Статус'], null, 'A3');
        $requestsSheet->getStyle('A3:E3')->getFont()->setBold(true);
        $rowNumber = 4;
        foreach ($report['requests'] as $request) {
            $requestsSheet->fromArray([
                $request['request_date'],
                $request['supplier_name'],
                $request['manager_full_name'],
                $request['products'],
                $request['status'],
            ], null, 'A'.$rowNumber);
            $rowNumber++;
        }

        // Sheet 3: Supplier analysis
        $supplierSheet = $spreadsheet->createSheet();
        $supplierSheet->setTitle('По поставщикам');
        $supplierSheet->fromArray(['Анализ поставок по поставщикам'], null, 'A1');
        $supplierSheet->getStyle('A1')->getFont()->setBold(true)->setSize(12);
        $supplierSheet->mergeCells('A1:D1');
        $supplierSheet->fromArray(['Поставщик', 'Заявок', 'Объем поставки', 'Доля, %'], null, 'A3');
        $supplierSheet->getStyle('A3:D3')->getFont()->setBold(true);
        $sRow = 4;
        $totalProducts = array_sum(array_map(fn($r) => (float) $r['total_products'], $report['by_supplier']));
        foreach ($report['by_supplier'] as $row) {
            $share = $totalProducts > 0 ? round((float) $row['total_products'] / $totalProducts * 100, 1) : 0;
            $supplierSheet->fromArray([$row['supplier_name'], (int) $row['requests_count'], (float) $row['total_products'], $share], null, 'A'.$sRow);
            $sRow++;
        }

        foreach ([$sheet, $requestsSheet, $supplierSheet] as $worksheet) {
            foreach (range('A', 'E') as $column) {
                $worksheet->getColumnDimension($column)->setAutoSize(true);
            }
        }

        return new StreamedResponse(static function () use ($spreadsheet): void {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="warehouse-report.xlsx"',
        ]);
    }

    private function warehouseDocx(array $report, array $filters): Response
    {
        $phpWord = new PhpWord();
        $section = $phpWord->addSection(['orientation' => 'landscape']);

        $section->addTitle('Аналитический отчет по складу и поставкам', 1);
        $section->addText('Продукт: '.($filters['q'] ?: 'Все')
            .'. Остатки: '.($filters['low'] === '1' ? 'только низкие' : 'все')
            .'. Статус заявок: '.($filters['status'] ?: 'Все'));

        // Введение
        $section->addTitle('1. Введение', 2);
        $section->addText('Настоящий отчет представляет собой комплексный анализ состояния складских запасов и поставочной деятельности организации. Целью исследования является оценка уровня обеспечения производственного процесса сырьем и материалами, выявление дефицитных позиций, анализ эффективности взаимодействия с поставщиками и формирование рекомендаций по оптимизации закупочной деятельности и управления запасами.');
        $section->addText('Управление запасами является критическим фактором операционной эффективности в сфере общественного питания. Недостаток ключевых продуктов ведет к риску невыполнения заказов и потери выручки, тогда как избыточные запасы создают замораживание оборотного капитала и риск порчи. Своевременное выявление дефицитных позиций и оперативное формирование заявок поставщикам являются основой бесперебойной работы.');

        // Ключевые показатели
        $section->addTitle('2. Ключевые показатели', 2);
        $summaryTable = $section->addTable(['borderSize' => 1, 'cellMargin' => 80]);
        $summaryTable->addRow();
        $summaryTable->addCell(5000, ['bgColor' => 'eef2f7'])->addText('Показатель', ['bold' => true]);
        $summaryTable->addCell(4000, ['bgColor' => 'eef2f7'])->addText('Значение', ['bold' => true]);
        $summaryTable->addRow();
        $summaryTable->addCell(5000)->addText('Количество позиций на складе');
        $summaryTable->addCell(4000)->addText((string) $report['products_count']);
        $summaryTable->addRow();
        $summaryTable->addCell(5000)->addText('Позиции с низким остатком');
        $summaryTable->addCell(4000)->addText((string) $report['low_count']);
        $summaryTable->addRow();
        $summaryTable->addCell(5000)->addText('Позиции с достаточным остатком');
        $summaryTable->addCell(4000)->addText((string) $report['ok_count']);
        $summaryTable->addRow();
        $summaryTable->addCell(5000)->addText('Общий объем запасов');
        $summaryTable->addCell(4000)->addText(number_format($report['total_quantity'], 2, ',', ' '));
        $summaryTable->addRow();
        $summaryTable->addCell(5000)->addText('Заявок поставщикам в пути');
        $summaryTable->addCell(4000)->addText((string) $report['pending_requests']);
        $lowPct = $report['products_count'] > 0 ? round($report['low_count'] / $report['products_count'] * 100, 1) : 0;
        $summaryTable->addRow();
        $summaryTable->addCell(5000)->addText('Доля дефицитных позиций');
        $summaryTable->addCell(4000)->addText($lowPct.'%');

        // Анализ остатков
        $section->addTextBreak(1);
        $section->addTitle('3. Анализ остатков продуктов', 2);
        $section->addText('Таблица ниже содержит детальную информацию о текущих остатках продуктов, минимально допустимых уровнях запасов и дате последнего пополнения. Позиции, отмеченные как "Требуется пополнение", находятся на уровне ниже минимально допустимого и требуют незамедлительного формирования заявок поставщикам для предотвращения дефицита.');
        $stockTable = $section->addTable(['borderSize' => 1, 'cellMargin' => 80]);
        $stockTable->addRow();
        foreach (['Продукт', 'Остаток', 'Минимум', 'Пополнение', 'Состояние'] as $col) {
            $stockTable->addCell(2000, ['bgColor' => 'eef2f7'])->addText($col, ['bold' => true]);
        }
        foreach ($report['stock'] as $item) {
            $stockTable->addRow();
            $stockTable->addCell(2000)->addText($item['product_name']);
            $stockTable->addCell(2000)->addText(number_format((float) $item['quantity'], 2, ',', ' '));
            $stockTable->addCell(2000)->addText(number_format((float) $item['min_quantity'], 2, ',', ' '));
            $stockTable->addCell(2000)->addText($item['last_restock_date'] ?: 'Нет данных');
            $stockTable->addCell(2000)->addText($item['is_low'] ? 'Требуется пополнение' : 'Достаточно');
        }

        // Анализ поставщиков
        $section->addTextBreak(1);
        $section->addTitle('4. Анализ поставок по поставщикам', 2);
        $section->addText('Оценка объемов поставок по поставщикам позволяет определить степень зависимости от конкретных контрагентов и оценить диверсификацию закупочных каналов. Концентрация закупок у одного поставщика повышает риски срыва поставок, в то время как излишняя фрагментация увеличивает транзакционные издержки.');
        $supplierTable = $section->addTable(['borderSize' => 1, 'cellMargin' => 80]);
        $supplierTable->addRow();
        $supplierTable->addCell(3500, ['bgColor' => 'eef2f7'])->addText('Поставщик', ['bold' => true]);
        $supplierTable->addCell(2000, ['bgColor' => 'eef2f7'])->addText('Заявок', ['bold' => true]);
        $supplierTable->addCell(2500, ['bgColor' => 'eef2f7'])->addText('Объем', ['bold' => true]);
        foreach ($report['by_supplier'] as $row) {
            $supplierTable->addRow();
            $supplierTable->addCell(3500)->addText($row['supplier_name']);
            $supplierTable->addCell(2000)->addText((string) $row['requests_count']);
            $supplierTable->addCell(2500)->addText(number_format((float) $row['total_products'], 2, ',', ' '));
        }

        // Заявки
        $section->addTextBreak(1);
        $section->addTitle('5. Журнал заявок поставщикам', 2);
        $reqTable = $section->addTable(['borderSize' => 1, 'cellMargin' => 80]);
        $reqTable->addRow();
        foreach (['Дата', 'Поставщик', 'Менеджер', 'Состав', 'Статус'] as $col) {
            $reqTable->addCell(2000, ['bgColor' => 'eef2f7'])->addText($col, ['bold' => true]);
        }
        foreach ($report['requests'] as $req) {
            $reqTable->addRow();
            $reqTable->addCell(2000)->addText($req['request_date']);
            $reqTable->addCell(2000)->addText($req['supplier_name']);
            $reqTable->addCell(2000)->addText($req['manager_full_name']);
            $reqTable->addCell(2000)->addText($req['products'] ?: 'Состав не указан');
            $reqTable->addCell(2000)->addText($req['status']);
        }

        // Оценка рисков
        $section->addTextBreak(1);
        $section->addTitle('6. Оценка сильных и слабых сторон', 2);
        $section->addText('Сильные стороны:', ['bold' => true]);
        $section->addListItem('Наличие автоматизированной системы контроля остатков с установленными минимальными порогами');
        $section->addListItem('Функционирующий механизм заявок поставщикам с отслеживанием статуса исполнения');
        $section->addListItem('Полная прослеживаемость цепочки поставок от заявки до оприходования на склад');
        $section->addText('Слабые стороны и зоны риска:', ['bold' => true]);
        if ($report['low_count'] > 0) {
            $section->addListItem($report['low_count'].' позиций из '.$report['products_count'].' находятся ниже минимально допустимого уровня, что создает риск невыполнения заказов');
        }
        $section->addListItem('Необходимость сокращения времени цикла от выявления дефицита до получения товара от поставщика');
        $section->addListItem('Зависимость от ограниченного числа поставщиков повышает риск срыва поставок');

        // Заключение
        $section->addTextBreak(1);
        $section->addTitle('7. Заключение и рекомендации', 2);
        $section->addText('На основании проведенного анализа рекомендуется: установить автоматическую систему уведомлений о достижении минимальных порогов запасов для исключения человеческого фактора; провести переговоры с поставщиками о сокращении сроков поставки для критически важных позиций; рассмотреть возможность создания страхового запаса по наиболее критичным продуктам; диверсифицировать базу поставщиков для снижения рисков зависимости от единственного контрагента; внедрить регулярную инвентаризацию для подтверждения соответствия учетных данных фактическим остаткам.');

        return $this->streamDocx($phpWord, 'warehouse-report.docx');
    }

    /* ═════════════════════════════════════════════
       PROFITABILITY — EXPORT METHODS
    ═════════════════════════════════════════════ */
    private function profitabilityPdf(array $report, array $filters): Response
    {
        $html = $this->renderView('reports/profitability_pdf.html.twig', [
            'filters' => $filters,
            'report' => $report,
            'total_overall_profit' => $report['total_profit'],
            'total_sold' => $report['total_sold'],
        ]);
        $dompdf = new Dompdf(['defaultFont' => 'DejaVu Sans']);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();
        return new Response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="profitability-report.pdf"',
        ]);
    }

    private function profitabilityHtmlDownload(array $report, array $filters): Response
    {
        $html = $this->renderView('reports/profitability_download.html.twig', [
            'filters' => $filters,
            'report' => $report,
            'total_overall_profit' => $report['total_profit'],
            'total_sold' => $report['total_sold'],
        ]);

        return new Response($html, 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="profitability-report.html"',
        ]);
    }

    private function profitabilityXlsx(array $report, array $filters): StreamedResponse
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Прибыльность');

        // Header
        $sheet->fromArray(['АНАЛИТИЧЕСКИЙ ОТЧЕТ ПО ПРИБЫЛЬНОСТИ БЛЮД'], null, 'A1');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->mergeCells('A1:G1');
        $filterDesc = 'Период: '.$filters['date_from'].' — '.$filters['date_to'];
        if (!empty($filters['manager_name'])) $filterDesc .= ', Менеджер: '.$filters['manager_name'];
        if (!empty($filters['price_category'])) $filterDesc .= ', Категория: '.$filters['price_category'];
        $sheet->fromArray([$filterDesc], null, 'A2');
        $sheet->mergeCells('A2:G2');

        // Key metrics
        $sheet->fromArray(['Ключевые показатели', ''], null, 'A4');
        $sheet->getStyle('A4')->getFont()->setBold(true)->setSize(12);
        $sheet->fromArray(['Показатель', 'Значение'], null, 'A5');
        $sheet->getStyle('A5:B5')->getFont()->setBold(true);
        $sheet->fromArray(['Количество блюд в анализе', count($report['items'])], null, 'A6');
        $sheet->fromArray(['Продано порций всего', $report['total_sold']], null, 'A7');
        $sheet->fromArray(['Совокупная прибыль', number_format($report['total_profit'], 2, ',', ' ').' руб.'], null, 'A8');
        $avgProfitPerPortion = $report['total_sold'] > 0 ? round($report['total_profit'] / $report['total_sold'], 2) : 0;
        $sheet->fromArray(['Средняя прибыль на порцию', number_format($avgProfitPerPortion, 2, ',', ' ').' руб.'], null, 'A9');

        // Dish detail
        $sheet->fromArray(['Блюдо', 'Категория', 'Себестоимость', 'Цена продажи', 'Маржа (прибыль/порция)', 'Продано порций', 'Общая прибыль'], null, 'A11');
        $sheet->getStyle('A11:G11')->getFont()->setBold(true);

        $rowNumber = 12;
        foreach ($report['items'] as $item) {
            $sheet->fromArray([
                $item['dish_name'],
                $item['price_category'],
                (float) $item['cost_price'],
                (float) $item['sale_price'],
                (float) $item['profit'],
                (float) $item['total_sold'],
                (float) $item['total_profit'],
            ], null, 'A'.$rowNumber);
            $rowNumber++;
        }
        $sheet->fromArray(['Итого', '', '', '', '', (float) $report['total_sold'], (float) $report['total_profit']], null, 'A'.$rowNumber);
        $sheet->getStyle('A'.$rowNumber.':G'.$rowNumber)->getFont()->setBold(true);

        // Category analysis sheet
        $catSheet = $spreadsheet->createSheet();
        $catSheet->setTitle('По категориям');
        $catSheet->fromArray(['Анализ прибыльности по ценовым категориям'], null, 'A1');
        $catSheet->getStyle('A1')->getFont()->setBold(true)->setSize(12);
        $catSheet->mergeCells('A1:E1');
        $catSheet->fromArray(['Категория', 'Блюд', 'Продано порций', 'Прибыль, руб.', 'Доля в прибыли, %'], null, 'A3');
        $catSheet->getStyle('A3:E3')->getFont()->setBold(true);
        $cRow = 4;
        foreach ($report['by_category'] as $row) {
            $share = $report['total_profit'] > 0 ? round((float) $row['total_profit'] / $report['total_profit'] * 100, 1) : 0;
            $catSheet->fromArray([$row['category'], $row['dish_count'], (float) $row['total_sold'], (float) $row['total_profit'], $share], null, 'A'.$cRow);
            $cRow++;
        }

        // Top dishes sheet
        $topSheet = $spreadsheet->createSheet();
        $topSheet->setTitle('Топ по прибыли');
        $topSheet->fromArray(['Наиболее прибыльные блюда (топ-10)'], null, 'A1');
        $topSheet->getStyle('A1')->getFont()->setBold(true)->setSize(12);
        $topSheet->mergeCells('A1:E1');
        $topSheet->fromArray(['Блюдо', 'Прибыль/порция', 'Продано', 'Общая прибыль', 'Доля, %'], null, 'A3');
        $topSheet->getStyle('A3:E3')->getFont()->setBold(true);
        $tRow = 4;
        foreach ($report['top_dishes'] as $row) {
            $share = $report['total_profit'] > 0 ? round((float) $row['total_profit'] / $report['total_profit'] * 100, 1) : 0;
            $topSheet->fromArray([$row['dish_name'], (float) $row['profit'], (float) $row['total_sold'], (float) $row['total_profit'], $share], null, 'A'.$tRow);
            $tRow++;
        }

        foreach (range('A', 'G') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }
        foreach (range('A', 'E') as $column) {
            $catSheet->getColumnDimension($column)->setAutoSize(true);
            $topSheet->getColumnDimension($column)->setAutoSize(true);
        }

        return new StreamedResponse(static function () use ($spreadsheet): void {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="profitability-report.xlsx"',
        ]);
    }

    private function profitabilityDocx(array $report, array $filters): Response
    {
        $phpWord = new PhpWord();
        $section = $phpWord->addSection(['orientation' => 'landscape']);

        $section->addTitle('Аналитический отчет по прибыльности блюд', 1);
        $section->addText('Период: '.$filters['date_from'].' — '.$filters['date_to']
            .($filters['manager_name'] ? '. Менеджер: '.$filters['manager_name'] : '')
            .($filters['price_category'] ? '. Категория: '.$filters['price_category'] : ''));

        // Введение
        $section->addTitle('1. Введение', 2);
        $section->addText('Настоящий отчет содержит результаты маржинального анализа меню организации за указанный период. Исследование направлено на оценку финансовой эффективности каждого блюда в ассортименте, определение вклада различных ценовых категорий в совокупную прибыль и выявление позиций, требующих оптимизации себестоимости или ценовой стратегии. Данный анализ является ключевым инструментом принятия решений в области меню-инжиниринга и управления ценообразованием.');
        $section->addText('Методология анализа базируется на расчете маржинальной прибыли как разницы между ценой реализации и себестоимостью продукции на порцию. Совокупная прибыль по каждому блюду определяется произведением маржинальной прибыли на количество реализованных порций. Для категоризации блюд используется ценовая сегментация: "Эконом" (до 300 руб.), "Стандарт" (300-600 руб.) и "Премиум" (свыше 600 руб.).');

        // Ключевые показатели
        $section->addTitle('2. Ключевые показатели', 2);
        $summaryTable = $section->addTable(['borderSize' => 1, 'cellMargin' => 80]);
        $summaryTable->addRow();
        $summaryTable->addCell(5000, ['bgColor' => 'eef2f7'])->addText('Показатель', ['bold' => true]);
        $summaryTable->addCell(4000, ['bgColor' => 'eef2f7'])->addText('Значение', ['bold' => true]);
        $summaryTable->addRow();
        $summaryTable->addCell(5000)->addText('Блюд в анализе');
        $summaryTable->addCell(4000)->addText((string) count($report['items']));
        $summaryTable->addRow();
        $summaryTable->addCell(5000)->addText('Продано порций');
        $summaryTable->addCell(4000)->addText((string) $report['total_sold']);
        $summaryTable->addRow();
        $summaryTable->addCell(5000)->addText('Совокупная прибыль');
        $summaryTable->addCell(4000)->addText(number_format($report['total_profit'], 2, ',', ' ').' руб.');
        $avgProfit = $report['total_sold'] > 0 ? round($report['total_profit'] / $report['total_sold'], 2) : 0;
        $summaryTable->addRow();
        $summaryTable->addCell(5000)->addText('Средняя прибыль на порцию');
        $summaryTable->addCell(4000)->addText(number_format($avgProfit, 2, ',', ' ').' руб.');

        // Анализ по категориям
        if (count($report['by_category']) > 0) {
            $section->addTextBreak(1);
            $section->addTitle('3. Анализ прибыльности по ценовым категориям', 2);
            $section->addText('Ценовая категоризация позволяет оценить вклад каждого ценового сегмента в формирование совокупной прибыли. Оптимальная структура меню предполагает баланс между объемами продаж и маржинальностью, при этом высокомаржинальные позиции формируют основу прибыли, а позиции массового спроса обеспечивают стабильный оборот.');
            $catTable = $section->addTable(['borderSize' => 1, 'cellMargin' => 80]);
            $catTable->addRow();
            $catTable->addCell(2500, ['bgColor' => 'eef2f7'])->addText('Категория', ['bold' => true]);
            $catTable->addCell(1500, ['bgColor' => 'eef2f7'])->addText('Блюд', ['bold' => true]);
            $catTable->addCell(2000, ['bgColor' => 'eef2f7'])->addText('Продано', ['bold' => true]);
            $catTable->addCell(2500, ['bgColor' => 'eef2f7'])->addText('Прибыль', ['bold' => true]);
            $catTable->addCell(1500, ['bgColor' => 'eef2f7'])->addText('Доля, %', ['bold' => true]);
            foreach ($report['by_category'] as $row) {
                $share = $report['total_profit'] > 0 ? round((float) $row['total_profit'] / $report['total_profit'] * 100, 1) : 0;
                $catTable->addRow();
                $catTable->addCell(2500)->addText($row['category']);
                $catTable->addCell(1500)->addText((string) $row['dish_count']);
                $catTable->addCell(2000)->addText((string) $row['total_sold']);
                $catTable->addCell(2500)->addText(number_format((float) $row['total_profit'], 2, ',', ' ').' руб.');
                $catTable->addCell(1500)->addText($share.'%');
            }
        }

        // Топ по прибыли
        if (count($report['top_dishes']) > 0) {
            $section->addTextBreak(1);
            $section->addTitle('4. Наиболее прибыльные блюда', 2);
            $section->addText('Идентификация наиболее прибыльных позиций меню позволяет сфокусировать коммерческие усилия на продвижении ключевых блюд и обеспечить оптимальное распределение ресурсов при закупке сырья и подготовке персонала.');
            $topTable = $section->addTable(['borderSize' => 1, 'cellMargin' => 80]);
            $topTable->addRow();
            $topTable->addCell(3000, ['bgColor' => 'eef2f7'])->addText('Блюдо', ['bold' => true]);
            $topTable->addCell(2000, ['bgColor' => 'eef2f7'])->addText('Прибыль/порция', ['bold' => true]);
            $topTable->addCell(1500, ['bgColor' => 'eef2f7'])->addText('Продано', ['bold' => true]);
            $topTable->addCell(2500, ['bgColor' => 'eef2f7'])->addText('Общая прибыль', ['bold' => true]);
            foreach ($report['top_dishes'] as $row) {
                $topTable->addRow();
                $topTable->addCell(3000)->addText($row['dish_name']);
                $topTable->addCell(2000)->addText(number_format((float) $row['profit'], 2, ',', ' ').' руб.');
                $topTable->addCell(1500)->addText((string) $row['total_sold']);
                $topTable->addCell(2500)->addText(number_format((float) $row['total_profit'], 2, ',', ' ').' руб.');
            }
        }

        // SWOT
        $section->addTextBreak(1);
        $section->addTitle('5. Оценка сильных и слабых сторон', 2);
        $section->addText('Сильные стороны:', ['bold' => true]);
        $section->addListItem('Наличие блюд с высокой маржинальностью, формирующих основу совокупной прибыли');
        $section->addListItem('Сбалансированная ценовая категоризация обеспечивает охват различных сегментов потребителей');
        $section->addListItem('Система учета себестоимости позволяет оперативно отслеживать рентабельность каждого блюда');
        $section->addText('Слабые стороны и зоны риска:', ['bold' => true]);
        $zeroSold = array_filter($report['items'], fn($i) => (float) $i['total_sold'] === 0.0);
        if (count($zeroSold) > 0) {
            $section->addListItem(count($zeroSold).' блюд не имели продаж в анализируемом периоде, что указывает на необходимость пересмотра их позиционирования в меню');
        }
        $lowMargin = array_filter($report['items'], fn($i) => (float) $i['profit'] > 0 && (float) $i['profit'] / (float) $i['sale_price'] < 0.3);
        if (count($lowMargin) > 0) {
            $section->addListItem(count($lowMargin).' блюд имеют уровень наценки ниже 30%, что может быть недостаточно для покрытия операционных расходов');
        }
        $section->addListItem('Зависимость совокупной прибыли от ограниченного числа высокомаржинальных блюд повышает риск снижения доходности при изменении потребительских предпочтений');

        // Заключение
        $section->addTextBreak(1);
        $section->addTitle('6. Заключение и рекомендации', 2);
        $section->addText('По результатам маржинального анализа рекомендуется: провести меню-инжиниринг с целью оптимизации ассортимента и исключения низкоэффективных позиций; усилить продвижение высокомаржинальных блюд через визуальный мерчандайзинг и рекомендации персонала; пересмотреть себестоимость блюд с низкой наценкой путем оптимизации рецептур или поиска альтернативных поставщиков сырья; рассмотреть возможность корректировки цен реализации для позиций с маржинальностью ниже среднерыночного уровня; внедрить регулярный мониторинг показателей прибыльности для оперативного реагирования на изменения рыночной конъюнктуры.');

        // Приложение - детализация
        $section->addTextBreak(1);
        $section->addTitle('Приложение. Детализация по блюдам', 2);
        $dataTable = $section->addTable(['borderSize' => 1, 'cellMargin' => 80]);
        $dataTable->addRow();
        foreach (['Блюдо', 'Категория', 'Себест.', 'Цена', 'Маржа', 'Продано', 'Общ. прибыль'] as $col) {
            $dataTable->addCell(1800, ['bgColor' => 'eef2f7'])->addText($col, ['bold' => true, 'size' => 9]);
        }
        foreach ($report['items'] as $item) {
            $dataTable->addRow();
            $dataTable->addCell(1800)->addText($item['dish_name'], ['size' => 9]);
            $dataTable->addCell(1800)->addText($item['price_category'], ['size' => 9]);
            $dataTable->addCell(1800)->addText(number_format((float) $item['cost_price'], 2, ',', ' '), ['size' => 9]);
            $dataTable->addCell(1800)->addText(number_format((float) $item['sale_price'], 2, ',', ' '), ['size' => 9]);
            $dataTable->addCell(1800)->addText(number_format((float) $item['profit'], 2, ',', ' '), ['size' => 9]);
            $dataTable->addCell(1800)->addText((string) $item['total_sold'], ['size' => 9]);
            $dataTable->addCell(1800)->addText(number_format((float) $item['total_profit'], 2, ',', ' '), ['size' => 9]);
        }

        return $this->streamDocx($phpWord, 'profitability-report.docx');
    }

    /* ═════════════════════════════════════════════
       SHARED HELPERS
    ═════════════════════════════════════════════ */
    private function streamDocx(PhpWord $phpWord, string $filename): StreamedResponse
    {
        return new StreamedResponse(static function () use ($phpWord): void {
            $writer = \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'Word2007');
            $writer->save('php://output');
        }, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }
}
