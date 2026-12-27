<?PHP

require_once(__DIR__.'/lib/functions.inc.php');

if (isset($_POST["export"]) && $_POST["export"]!="") {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment;filename=tasmobackup_devices.csv');

    $fp = fopen('php://output', 'w');
    foreach (dbDevices() as $i => $row) {
        unset($row['http_api'], $row['topic']); // only for our own use
        if ($i === 0)
            fputcsv($fp, array_keys($row), ',', '"', '\\');
        fputcsv($fp, tbCsvRow($row), ',', '"', '\\');
    }
    fclose($fp);
}
//header("Location: settings.php");
?>
