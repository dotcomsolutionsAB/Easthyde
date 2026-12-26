<?php
session_start();

require '../../vendor/autoload.php';
require_once '../connect.php';
require_once '../fy_access.php';

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

function sundry_fail($message, $code = 400) {
	http_response_code($code);
	header('Content-Type: text/plain; charset=utf-8');
	echo $message;
	exit;
}

function sundry_amount($value) {
	return round((float)$value, 2);
}

function sundry_opening_for_year($json, $year) {
	$decoded = json_decode((string)$json, true);
	if (!is_array($decoded)) {
		return 0.0;
	}
	$years = is_array($decoded['year'] ?? null) ? $decoded['year'] : array();
	$balances = is_array($decoded['balance'] ?? null) ? $decoded['balance'] : array();
	$len = count($years);
	for ($i = 0; $i < $len; $i++) {
		if (($years[$i] ?? '') == $year) {
			return sundry_amount($balances[$i] ?? 0);
		}
	}
	return 0.0;
}

function sundry_add_amount(&$map, $name, $amount) {
	$name = (string)$name;
	if ($name === '') {
		return;
	}
	if (!isset($map[$name])) {
		$map[$name] = 0.0;
	}
	$map[$name] = sundry_amount($map[$name] + sundry_amount($amount));
}

function sundry_is_secondary($series) {
	return strtoupper(trim((string)$series)) === 'SECONDARY';
}

function sundry_series_included($series, $filter) {
	if ($filter === 'all') {
		return true;
	}
	return ($filter === 'secondary') === sundry_is_secondary($series);
}

function sundry_sum_by_party($db, $sql, $filter) {
	$map = array();
	$result = $db->query($sql);
	if (!$result) {
		sundry_fail('Could not load balance totals: ' . $db->error, 500);
	}
	while ($row = $result->fetch_assoc()) {
		if (!sundry_series_included($row['series'] ?? '', $filter)) {
			continue;
		}
		sundry_add_amount($map, $row['party'] ?? '', $row['amt'] ?? 0);
	}
	return $map;
}

function sundry_sum_payments($db, $start, $end, $filter) {
	$pi_series = array();
	$pi_query = $db->query('SELECT supplier_name, pi_no, series FROM purchase_invoice');
	if (!$pi_query) {
		sundry_fail('Could not load purchase invoices: ' . $db->error, 500);
	}
	while ($row = $pi_query->fetch_assoc()) {
		$pi_series[(string)($row['supplier_name'] ?? '') . '|' . (string)($row['pi_no'] ?? '')] = (string)($row['series'] ?? '');
	}

	$map = array();
	$esc_start = $db->real_escape_string($start);
	$esc_end = $db->real_escape_string($end);
	$result = $db->query("SELECT supplier, amount, purchase_invoice FROM payments WHERE `date` BETWEEN '$esc_start' AND '$esc_end'");
	if (!$result) {
		sundry_fail('Could not load payments: ' . $db->error, 500);
	}
	while ($row = $result->fetch_assoc()) {
		$supplier = (string)($row['supplier'] ?? '');
		$amount = sundry_amount(str_replace(',', '', (string)($row['amount'] ?? 0)));
		$secondary_amount = 0.0;

		$allocations = json_decode($row['purchase_invoice'] ?? '', true);
		if (is_array($allocations) && is_array($allocations['pi_no'] ?? null)) {
			foreach ($allocations['pi_no'] as $i => $pi_no) {
				$series = $pi_series[$supplier . '|' . (string)$pi_no] ?? '';
				if (sundry_is_secondary($series)) {
					$secondary_amount += sundry_amount(str_replace(',', '', (string)($allocations['amount'][$i] ?? 0)));
				}
			}
		}
		$secondary_amount = min(sundry_amount($secondary_amount), $amount);

		if ($filter === 'secondary') {
			sundry_add_amount($map, $supplier, $secondary_amount);
		} elseif ($filter === 'primary') {
			sundry_add_amount($map, $supplier, $amount - $secondary_amount);
		} else {
			sundry_add_amount($map, $supplier, $amount);
		}
	}
	return $map;
}

function sundry_write_sheet($sheet, $title, $heading, $fy_label, $as_on_label, $name_header, $outstanding_header, $advance_header, $rows) {
	$sheet->setTitle($title);
	$sheet->mergeCells('A1:E1');
	$sheet->setCellValue('A1', $heading);
	$sheet->mergeCells('A2:E2');
	$sheet->setCellValue('A2', 'Financial Year: ' . $fy_label);
	$sheet->mergeCells('A3:E3');
	$sheet->setCellValue('A3', 'As on: ' . $as_on_label);

	$sheet->setCellValue('A5', 'SN');
	$sheet->setCellValue('B5', $name_header);
	$sheet->setCellValue('C5', 'GSTIN');
	$sheet->setCellValue('D5', $outstanding_header);
	$sheet->setCellValue('E5', $advance_header);

	$sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
	$sheet->getStyle('A5:E5')->getFont()->setBold(true);
	$sheet->getStyle('A5:E5')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('D9E2F3');
	$sheet->getStyle('A5:E5')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

	$row_num = 6;
	$sn = 1;
	$outstanding_total = 0.0;
	$advance_total = 0.0;

	foreach ($rows as $row) {
		$sheet->setCellValue('A' . $row_num, $sn);
		$sheet->setCellValueExplicit('B' . $row_num, (string)$row['name'], DataType::TYPE_STRING);
		$sheet->setCellValueExplicit('C' . $row_num, (string)$row['gstin'], DataType::TYPE_STRING);
		$sheet->setCellValue('D' . $row_num, $row['outstanding']);
		$sheet->setCellValue('E' . $row_num, $row['advance']);
		$sheet->getStyle('D' . $row_num . ':E' . $row_num)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1);
		$outstanding_total += $row['outstanding'];
		$advance_total += $row['advance'];
		$row_num++;
		$sn++;
	}

	$sheet->setCellValue('B' . $row_num, 'Total');
	$sheet->setCellValue('D' . $row_num, sundry_amount($outstanding_total));
	$sheet->setCellValue('E' . $row_num, sundry_amount($advance_total));
	$sheet->getStyle('A' . $row_num . ':E' . $row_num)->getFont()->setBold(true);
	$sheet->getStyle('D' . $row_num . ':E' . $row_num)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1);

	foreach (range('A', 'E') as $column) {
		$sheet->getColumnDimension($column)->setAutoSize(true);
	}
	$sheet->freezePane('A6');
}

if (empty($_SESSION['username']) || empty($_SESSION['userlevel'])) {
	sundry_fail('Please login to download this Excel.', 401);
}

$start = $_SESSION['start'] ?? '';
$end = $_SESSION['end'] ?? '';

$fy_param = trim((string)($_REQUEST['fy'] ?? ''));
if ($fy_param !== '') {
	if (!preg_match('/^\d{4}-\d{2}$/', $fy_param)) {
		sundry_fail('Invalid financial year.');
	}
	if (($_SESSION['fy_locked'] ?? '0') === '1' && $fy_param !== (string)($_SESSION['allowed_fy'] ?? '')) {
		sundry_fail('You do not have access to financial year ' . $fy_param . '.', 403);
	}
	list($start, $end) = fy_build_date_range_from_label($fy_param);
	$start = (string)$start;
	$end = (string)$end;
}

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end)) {
	sundry_fail('Financial year session is not set. Please re-login or select a financial year.');
}

$start_month = (int)date('m', strtotime($start));
if ($start_month > 3 && $start_month <= 12) {
	$client_start_year = (int)date('Y', strtotime($start));
	$client_end_year = $client_start_year + 1;
} else {
	$client_start_year = (int)date('Y', strtotime($start)) - 1;
	$client_end_year = (int)date('Y', strtotime($start));
}
$client_year = $client_start_year . '-' . substr((string)$client_end_year, 2, 2);

$supplier_start_year = (int)date('Y', strtotime($start));
$supplier_end_year = (int)date('Y', strtotime($end));
$supplier_year = $supplier_start_year . '-' . substr((string)$supplier_end_year, 2, 2);

$fy_label = date('d-m-Y', strtotime($start)) . ' to ' . date('d-m-Y', strtotime($end));
$as_on_label = date('d-m-Y', strtotime($end));

$series_filter = strtolower(trim((string)($_REQUEST['series'] ?? 'all')));
if (!in_array($series_filter, array('primary', 'secondary', 'all'), true)) {
	$series_filter = 'all';
}
$series_labels = array('primary' => 'Primary', 'secondary' => 'Secondary', 'all' => 'Primary + Secondary');
$series_label = $series_labels[$series_filter];
$include_opening = ($series_filter !== 'secondary');

$esc_start = $db->real_escape_string($start);
$esc_end = $db->real_escape_string($end);

$sales = sundry_sum_by_party(
	$db,
	"SELECT client_name AS party, series, SUM(total) AS amt FROM sales_invoice WHERE cancelled = 0 AND si_date BETWEEN '$esc_start' AND '$esc_end' GROUP BY client_name, series",
	$series_filter
);
$receipts = sundry_sum_by_party(
	$db,
	"SELECT client AS party, series, SUM(amount) AS amt FROM receipts WHERE `date` BETWEEN '$esc_start' AND '$esc_end' GROUP BY client, series",
	$series_filter
);
$purchases = sundry_sum_by_party(
	$db,
	"SELECT supplier_name AS party, series, SUM(total) AS amt FROM purchase_invoice WHERE pi_date BETWEEN '$esc_start' AND '$esc_end' GROUP BY supplier_name, series",
	$series_filter
);
$payments = sundry_sum_payments($db, $start, $end, $series_filter);

$clients = array();
$client_query = $db->query('SELECT * FROM clients ORDER BY name');
if (!$client_query) {
	sundry_fail('Could not load clients: ' . $db->error, 500);
}
while ($row = $client_query->fetch_assoc()) {
	$name = (string)($row['name'] ?? '');
	if ($name === '') {
		continue;
	}
	$clients[] = $row;
}

$suppliers = array();
$supplier_query = $db->query('SELECT * FROM suppliers ORDER BY name');
if (!$supplier_query) {
	sundry_fail('Could not load suppliers: ' . $db->error, 500);
}
while ($row = $supplier_query->fetch_assoc()) {
	$name = (string)($row['name'] ?? '');
	if ($name === '') {
		continue;
	}
	$suppliers[] = $row;
}

$debtor_rows = array();
foreach ($clients as $row) {
	$name = (string)$row['name'];
	$opening = $include_opening ? sundry_opening_for_year($row['new_opening_balance'] ?? '', $client_year) : 0.0;
	$debit = ($opening > 0) ? $opening : 0.0;
	$credit = ($opening < 0) ? abs($opening) : 0.0;
	$debit += $sales[$name] ?? 0;
	$credit += $receipts[$name] ?? 0;

	$net = sundry_amount($debit - $credit);
	$outstanding = ($net > 0) ? $net : 0.0;
	$advance = ($net < 0) ? abs($net) : 0.0;
	if ($outstanding == 0.0 && $advance == 0.0) {
		continue;
	}
	$debtor_rows[] = array(
		'name' => $name,
		'gstin' => (string)($row['gstin'] ?? ''),
		'outstanding' => $outstanding,
		'advance' => $advance,
	);
}

$creditor_rows = array();
foreach ($suppliers as $row) {
	$name = (string)$row['name'];
	$opening = $include_opening ? sundry_opening_for_year($row['new_opening_balance'] ?? '', $supplier_year) : 0.0;
	$credit = $opening;
	$debit = 0.0;
	$credit += $purchases[$name] ?? 0;
	$debit += $payments[$name] ?? 0;

	$net = sundry_amount($credit - $debit);
	$outstanding = ($net > 0) ? $net : 0.0;
	$advance = ($net < 0) ? abs($net) : 0.0;
	if ($outstanding == 0.0 && $advance == 0.0) {
		continue;
	}
	$creditor_rows[] = array(
		'name' => $name,
		'gstin' => (string)($row['gstin'] ?? ''),
		'outstanding' => $outstanding,
		'advance' => $advance,
	);
}

$spreadsheet = new Spreadsheet();
$debtor_sheet = $spreadsheet->getActiveSheet();
sundry_write_sheet(
	$debtor_sheet,
	'Sundry Debtors',
	'Sundry Debtors - ' . $series_label,
	$fy_label,
	$as_on_label,
	'Client',
	'Outstanding',
	'Advance',
	$debtor_rows
);

$creditor_sheet = $spreadsheet->createSheet();
sundry_write_sheet(
	$creditor_sheet,
	'Sundry Creditors',
	'Sundry Creditors - ' . $series_label,
	$fy_label,
	$as_on_label,
	'Supplier',
	'Outstanding',
	'Advance Paid',
	$creditor_rows
);

$spreadsheet->setActiveSheetIndex(0);

$filename = 'sundry_debtors_creditors_' . $client_year;
if ($series_filter !== 'all') {
	$filename .= '_' . $series_filter;
}
$filename .= '.xlsx';
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: max-age=0');
header('Pragma: public');

$writer = new Xlsx($spreadsheet);
$writer->save('php://output');
exit;
