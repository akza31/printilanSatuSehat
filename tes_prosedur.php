<?php
set_time_limit(0);
require_once 'services/FhirService.php';
require_once 'services/Database.php';

//area koneksi db
$conn = Database::connect('db_rme');
$conn2 = Database::connect('db_billing');
$conn3 = Database::connect('db_satu_sehat');
//akhir area koneksi db
/* configuration */ 

$tok2 = $conn3->query("SELECT token_key FROM satu_sehat.pengaturan LIMIT 1");
$token   = $tok2->fetch_assoc()['token_key']; // bearer token
$baseUrl = 'https://api-satusehat.kemkes.go.id/fhir-r4/v1';

$fhir = new FhirService($baseUrl, $token);
$timezone  = new DateTimeZone('Asia/Jakarta');

// $datetime  = new DateTime("$tgl_masuk $jam_masuk", $timezone);
// $datetime2 = new DateTime("$tgl_keluar $jam_keluar", $timezone);

//koding procedure
$result = $conn->query("select dr.no_reg,s.nama,s.kd_dr,dr.tgl_masuk, dr.jam_masuk, s.registered,dr.icd1, dr.pd1 from inacbg.diag_rj dr 
left join rme.soap s
on s.no_reg = dr.no_reg and s.tgl_masuk = dr.tgl_masuk and s.jam_masuk = dr.jam_masuk 
where dr.tgl_masuk >='$tgl_masuk' and dr.tgl_masuk <='$tgl_masuk' AND (pd1  IS NOT NULL AND pd1  <> '') and dr.deleted is NULL LIMIT 1000");
$data = [];
while ($row = $result->fetch_assoc()) {
    $key = $row['no_reg'].'|'.$row['tgl_masuk'].'|'.$row['jam_masuk'];
    $data[$key] = [
        'icd9_code' => $row['pd1'],
        'no_rm' => $row['no_reg'],
        'tgl_masuk' => $row['tgl_masuk'],
        'jam_masuk' => $row['jam_masuk'],  
        'icd10_code' => $row['icd1'],
        'tgl_keluar' => $row['registered']
    ];
     if (!empty($row['pd1'])) {
        $icd9List[] = $row['pd1'];

    }
   

$no_rm_list[] = $row['no_reg'];
}

$placeholders = implode(',', array_fill(0, count($no_rm_list), '?'));

//enconter

// isih salah
$sqx = "
    select e.id as encon, e.practitioner_id as dpr,e.patient_id, e.no_reg, e.tgl_masuk, e.jam_masuk from satu_sehat.encounter e
    where e.no_reg IN ($placeholders)
";

$stmx = $conn3->prepare($sqx);

$types = str_repeat('s', count($no_rm_list));
$stmx->bind_param($types, ...$no_rm_list);
$stmx->execute();
$resultx = $stmx->get_result();
// var_dump($resultx->fetch_all(MYSQLI_ASSOC));die;
$satset = [];
while ($row = $resultx->fetch_assoc()) {
    $key = $row['no_reg'].'|'.$row['tgl_masuk'].'|'.$row['jam_masuk'];
    $satset[$key] = [
        'encounter_id' => $row['encon'],
        'practitioner_id' => $row['dpr'],
        'patient_id' => $row['patient_id'],
        'no_reg' => $row['no_reg'],
        'tgl_masuk' => $row['tgl_masuk'],
        'jam_masuk' => $row['jam_masuk']
    ];
}

//encounter

//kodingan
$sql = "
    SELECT *
    FROM keuangan.master_px_snmd
    WHERE icd IN (?" . str_repeat(",?", count($icd9List) - 1) . ")
";

$stmt = $conn2->prepare($sql);

$types = str_repeat('s', count($icd9List));
$stmt->bind_param($types, ...$icd9List);

$stmt->execute();
$result2 = $stmt->get_result();
// var_dump($result2->fetch_all(MYSQLI_ASSOC));die;
$snmdData = [];
while ($row = $result2->fetch_assoc()) {
    $snmdData[$row['icd']] = [
        'snm_code'    => $row['snomed'],
        'snm_text'    => $row['Ket'],
        // 'icd10_code'  => $row['icd10_code'],
        'icd9_display' => $row['nmicd']
    ];
}
//end kodingan

$procedures = []; // ← kumpulkan semua Procedure di sini

foreach ($data as $item) {

    // =========================
    // AMBIL DATA
    // =========================
    $icd9_code  = $item['icd9_code'];
    $ihs_no_rm  = $item['no_rm'];
    $tgl_masuk  = $item['tgl_masuk'];
    $jam_masuk  = $item['jam_masuk'];
    $tgl_keluar = $item['tgl_keluar'] ?? null;
    $icd10_code = $item['icd10_code'] ?? null;

    // =========================
    // VALIDASI WAJIB
    // =========================
    if (!$icd9_code || !$ihs_no_rm || !$tgl_masuk || !$jam_masuk) {
        continue; // lewati data rusak (penting untuk cron)
    }

    // =========================
    // DATETIME
    // =========================
    $start = new DateTime("$tgl_masuk $jam_masuk", $timezone);
    $start_time = $start->format('Y-m-d\TH:i:sP');

    if (!empty($tgl_keluar)) {
        $end = new DateTime($tgl_keluar, $timezone);
        if (strlen($tgl_keluar) <= 10) {
            $end->setTime(23, 59, 59);
        }
    } else {
        $end = clone $start;
        $end->modify('+10 minutes');
    }

    $end_time = $end->format('Y-m-d\TH:i:sP');

    // =========================
    // MAPPING MASTER
    // =========================
    $snm_code      = $snmdData[$icd9_code]['snm_code'] ?? null;
    $snm_text      = $snmdData[$icd9_code]['snm_text'] ?? null;
    $icd9_display  = $snmdData[$icd9_code]['icd9_display'] ?? null;
    $note_text     = $icd9_display ?? 'Tindakan medis';

    // SATUSEHAT mapping
    $key = $ihs_no_rm.'|'.$tgl_masuk.'|'.$jam_masuk;
    $encounter_ref   = $satset[$key]['encounter_id'] ?? null;
    $practitioner_id = $satset[$key]['practitioner_id'] ?? null;
    $patient_id      = $satset[$key]['patient_id'] ?? null;

    // =========================
    // VALIDASI FHIR WAJIB
    // =========================
    if (!$patient_id || !$encounter_ref || !$practitioner_id || !$snm_code) {
        continue; // cron aman
    }

    // =========================
    // BUILD PROCEDURE
    // =========================
    $procedures[] = [
        "resourceType" => "Procedure",
        "status" => "completed",

        "category" => [
            "coding" => [
                [
                    "system"  => "http://snomed.info/sct",
                    "code"    => $snm_code,
                    "display" => $snm_text
                ]
            ],
            "text" => $snm_text
        ],

        "code" => [
            "coding" => [
                [
                    "system"  => "http://hl7.org/fhir/sid/icd-9-cm",
                    "code"    => $icd9_code,
                    "display" => $icd9_display
                ]
            ]
        ],

        "subject" => [
            "reference" => "Patient/$patient_id"
        ],

        "encounter" => [
            "reference" => "Encounter/$encounter_ref",
            "display"   => "Tindakan $note_text"
        ],

        "performedPeriod" => [
            "start" => $start_time,
            "end"   => $end_time
        ],

        "performer" => [
            [
                "actor" => [
                    "reference" => "Practitioner/$practitioner_id"
                ]
            ]
        ],

        "reasonCode" => [
            [
                "coding" => [
                    [
                        "system" => "http://hl7.org/fhir/sid/icd-10",
                        "code"   => $icd10_code,
                        "display"=> "" // bisa dikosongkan
                    ]
                ]
            ]
        ],

        "note" => [
            [
                "text" => $note_text
            ]
        ]
    ];
}
// var_dump($token);die;
// echo '<pre>';
// echo json_encode($procedures, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
// echo '</pre>';

// var_dump($procedures);die;
// // Kirim data Procedure ke server FHIR   

foreach ($procedures as $procedure) {
    try {
        $result = $fhir->sendProcedure($procedure);
        echo "OK: " . $result['http_code'] . PHP_EOL;
    } catch (Exception $e) {
        error_log($e->getMessage());
    }
}

