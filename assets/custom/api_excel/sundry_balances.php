<?php
session_start();

require '../../vendor/autoload.php';
require_once '../connect.php';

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

function sundry_sum_by_party($db, $sql, $start, $end) {
	$map = array();
	$stmt = $db->prepare($sql);
	if (!$stmt) {
		sundry_fail('Could not prepare balance query.', 500);
	}
	$stmt->bind_param('ss', $start, $end);
	if (!$stmt->execute()) {
		$stmt->close();
		sundry_fail('Could not load balance totals.', 500);
	}
	$result = $stmt->get_result();
	if ($result) {
		while ($row = $result->fetch_assoc()) {
			sundry_add_amount($map, $row['party'] ?? '', $row['amt'] ?? 0);
		}
	}
	$stmt->close();
	return $map;
}

function sundry_apply_journals($db, $start, $end, &$client_debit, &$client_credit, &$supplier_debit, &$supplier_credit, $client_names, $supplier_names) {
	$stmt = $db->prepare('SELECT items FROM journal WHERE `date` BETWEEN ? AND ?');
	if (!$stmt) {
		return;
	}
	$stmt->bind_param('ss', $start, $end);
	if (!$stmt->execute()) {
		$stmt->close();
		return;
	}
	$result = $stmt->get_result();
	if (!$result) {
		$stmt->close();
		return;
	}
	while ($row = $result->fetch_assoc()) {
		$items = json_decode($row['items'] ?? '', true);
		if (!is_array($items)) {
			continue;
		}

		$lines = array();
		if (isset($items['master']) && is_array($items['master'])) {
			$len = count($items['master']);
			for ($i = 0; $i < $len; $i++) {
				$lines[] = array(
					'master' => $items['master'][$i] ?? '',
					'debit' => $items['debit'][$i] ?? 0,
					'credit' => $items['credit'][$i] ?? 0,
				);
			}
		} else {
			foreach ($items as $line) {
				if (!is_array($line)) {
					continue;
				}
				$lines[] = array(
					'master' => $line['master'] ?? '',
					'debit' => $line['debit'] ?? 0,
					'credit' => $line['credit'] ?? 0,
				);
			}
		}

		foreach ($lines as $line) {
			$master = (string)($line['master'] ?? '');
			if ($master === '') {
				continue;
			}
			$debit = sundry_amount($line['debit'] ?? 0);
			$credit = sundry_amount($line['credit'] ?? 0);
			if (isset($client_names[$master])) {
				sundry_add_amount($client_debit, $master, $debit);
				sundry_add_amount($client_credit, $master, $credit);
			}
			if (isset($supplier_names[$master])) {
				sundry_add_amount($supplier_debit, $master, $debit);
				sundry_add_amount($supplier_credit, $master, $credit);
			}
		}
	}
	$stmt->close();
}

function sundry_write_sheet($sheet, $title, $fy_label, $as_on_label, $name_header, $outstanding_header, $advance_header, $rows) {
	$sheet->setTitle($title);
	$sheet->mergeCells('A1:E1');
	$sheet->setCellValue('A1', $title);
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
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end)) {
	sundry_fail('Financial year session is not set. Please re-login or select a financial year.');
}

$today = date('Y-m-d');
$as_on = $end;
if (strtotime($end) > strtotime($today)) {
	$as_on = $today;
}
if (strtotime($as_on) < strtotime($start)) {
	$as_on = $start;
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
$as_on_label = date('d-m-Y', strtotime($as_on));

$sales = sundry_sum_by_party(
	$db,
	"SELECT client_name AS party, SUM(total) AS amt FROM sales_invoice WHERE cancelled = 0 AND (series IS NULL OR series = '' OR series <> 'SECONDARY') AND si_date BETWEEN ? AND ? GROUP BY client_name",
	$start,
	$as_on
);
$credit_notes = sundry_sum_by_party(
	$db,
	'SELECT client AS party, SUM(total) AS amt FROM credit_note WHERE cn_date BETWEEN ? AND ? GROUP BY client',
	$start,
	$as_on
);
$receipts = sundry_sum_by_party(
	$db,
	'SELECT client AS party, SUM(amount) AS amt FROM receipts WHERE `date` BETWEEN ? AND ? GROUP BY client',
	$start,
	$as_on
);
$purchases = sundry_sum_by_party(
	$db,
	"SELECT supplier_name AS party, SUM(total) AS amt FROM purchase_invoice WHERE (series IS NULL OR series = '' OR series <> 'SECONDARY') AND pi_date BETWEEN ? AND ? GROUP BY supplier_name",
	$start,
	$as_on
);
$debit_notes = sundry_sum_by_party(
	$db,
	'SELECT supplier AS party, SUM(total) AS amt FROM debit_note WHERE dn_date BETWEEN ? AND ? GROUP BY supplier',
	$start,
	$as_on
);
$payments = sundry_sum_by_party(
	$db,
	'SELECT supplier AS party, SUM(amount) AS amt FROM payments WHERE `date` BETWEEN ? AND ? GROUP BY supplier',
	$start,
	$as_on
);

$client_journal_debit = array();
$client_journal_credit = array();
$supplier_journal_debit = array();
$supplier_journal_credit = array();
$client_names = array();
$supplier_names = array();

$clients = array();
$client_query = $db->query('SELECT name, gstin, new_opening_balance FROM clients ORDER BY name');
if (!$client_query) {
	sundry_fail('Could not load clients.', 500);
}
while ($row = $client_query->fetch_assoc()) {
	$name = (string)($row['name'] ?? '');
	if ($name === '') {
		continue;
	}
	$client_names[$name] = true;
	$clients[] = $row;
}

$suppliers = array();
$supplier_query = $db->query('SELECT name, gstin, new_opening_balance FROM suppliers ORDER BY name');
if (!$supplier_query) {
	sundry_fail('Could not load suppliers.', 500);
}
while ($row = $supplier_query->fetch_assoc()) {
	$name = (string)($row['name'] ?? '');
	if ($name === '') {
		continue;
	}
	$supplier_names[$name] = true;
	$suppliers[] = $row;
}

sundry_apply_journals(
	$db,
	$start,
	$as_on,
	$client_journal_debit,
	$client_journal_credit,
	$supplier_journal_debit,
	$supplier_journal_credit,
	$client_names,
	$supplier_names
);

$debtor_rows = array();
foreach ($clients as $row) {
	$name = (string)$row['name'];
	$opening = sundry_opening_for_year($row['new_opening_balance'] ?? '', $client_year);
	$debit = ($opening > 0) ? $opening : 0.0;
	$credit = ($opening < 0) ? abs($opening) : 0.0;
	$debit += $sales[$name] ?? 0;
	$debit += $client_journal_debit[$name] ?? 0;
	$credit += $credit_notes[$name] ?? 0;
	$credit += $receipts[$name] ?? 0;
	$credit += $client_journal_credit[$name] ?? 0;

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
	$opening = sundry_opening_for_year($row['new_opening_balance'] ?? '', $supplier_year);
	$credit = $opening;
	$debit = 0.0;
	$credit += $purchases[$name] ?? 0;
	$credit += $supplier_journal_credit[$name] ?? 0;
	$debit += $debit_notes[$name] ?? 0;
	$debit += $payments[$name] ?? 0;
	$debit += $supplier_journal_debit[$name] ?? 0;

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
	$fy_label,
	$as_on_label,
	'Supplier',
	'Outstanding',
	'Advance Paid',
	$creditor_rows
);

$spreadsheet->setActiveSheetIndex(0);

$filename = 'sundry_debtors_creditors.xlsx';
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: max-age=0');
header('Pragma: public');

$writer = new Xlsx($spreadsheet);
$writer->save('php://output');
exit;
