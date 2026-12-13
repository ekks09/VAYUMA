<?php
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/csrf.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: ../login.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../add_produce.php');
    exit;
}

function vayuma_fail_produce_listing(string $message): void
{
    $listBack = (string)($_POST['return_to'] ?? '');
    if (preg_match('/^[a-zA-Z0-9._-]+\.php$/', $listBack)) {
        $_SESSION['drawer_error'] = $message;
        header('Location: ../' . $listBack);
        exit;
    }
    $_SESSION['produce_listing_error'] = $message;
    header('Location: ../add_produce.php');
    exit;
}

if (!vayuma_csrf_valid()) {
    vayuma_fail_produce_listing('Your session expired. Refresh the form and try again.');
}

require_once __DIR__ . '/../lib/farmer_verification.php';
require_once __DIR__ . '/../includes/language.php';
// 2026-12-13 user order: verification must never block listing — the identity
// wall made the marketplace unusable. Any signed-in farmer may list; the
// Verified badge remains available through profile completion.

$farmerId = (int)$_SESSION['user_id'];
$postString = static function (string $key): string {
    $value = $_POST[$key] ?? '';
    return is_string($value) ? trim($value) : '';
};
$produceName = $postString('produce_name');
$categoryId = filter_var($_POST['category_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$quantityInput = $postString('quantity');
$unit = $postString('unit');
$priceInput = $postString('price_per_unit');
$location = $postString('location');
$harvestDate = $postString('harvest_date');
$description = $postString('description');
$availability = $postString('availability');
if (!in_array($availability, ['ready', 'preharvest', 'bulk'], true)) $availability = 'ready';
/* Availability column is optional until its migration runs (spec §4.1). */
$spHasAvail = false;
try {
    $spRes = $conn->query("SHOW COLUMNS FROM produce_listings LIKE 'availability'");
    if ($spRes) { $spHasAvail = $spRes->num_rows > 0; $spRes->close(); }
} catch (Throwable $e) { $spHasAvail = false; }

if ($produceName === '' || $categoryId === false || $categoryId === null || $quantityInput === '' || $unit === '' || $priceInput === '' || $location === '') {
    vayuma_fail_produce_listing('Complete all required fields before publishing your listing.');
}

if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $quantityInput) || (float)$quantityInput <= 0) {
    vayuma_fail_produce_listing('Enter a quantity greater than zero with no more than two decimal places.');
}

if (!preg_match('/^\d{1,10}(?:\.\d{1,2})?$/', $priceInput)) {
    vayuma_fail_produce_listing('Enter a valid price with no more than two decimal places.');
}

if ($harvestDate !== '') {
    $date = DateTime::createFromFormat('!Y-m-d', $harvestDate);
    if (!$date || $date->format('Y-m-d') !== $harvestDate) {
        vayuma_fail_produce_listing('Choose a valid harvest date.');
    }
} else {
    $harvestDate = null;
}

try {
    $categoryStmt = $conn->prepare('SELECT name FROM produce_categories WHERE id = ? AND is_active = 1 LIMIT 1');
    if (!$categoryStmt) {
        throw new mysqli_sql_exception('Unable to prepare active category lookup.');
    }
    $categoryStmt->bind_param('i', $categoryId);
    $categoryStmt->execute();
    $categoryName = (string)($categoryStmt->get_result()->fetch_assoc()['name'] ?? '');
    $categoryStmt->close();
} catch (mysqli_sql_exception $exception) {
    error_log('Produce category validation failed: ' . $exception->getMessage());
    vayuma_fail_produce_listing('We could not verify the selected category. Please try again.');
}

if ($categoryName === '') {
    vayuma_fail_produce_listing('Choose an active produce category.');
}

$imagePath = null;
$uploadedFile = null;
if (isset($_FILES['image'])) {
    if (!is_array($_FILES['image']) || !isset($_FILES['image']['error'])) {
        vayuma_fail_produce_listing('The image upload is invalid. Choose the file again and retry.');
    }
    $file = $_FILES['image'];
    if ($file['error'] === UPLOAD_ERR_NO_FILE) {
        $file = null;
    } elseif ($file['error'] !== UPLOAD_ERR_OK) {
        vayuma_fail_produce_listing('The image could not be uploaded. Choose it again and retry.');
    }
    if ($file !== null && (!isset($file['tmp_name'], $file['size']) || !is_string($file['tmp_name']) || !is_uploaded_file($file['tmp_name']))) {
        vayuma_fail_produce_listing('The image upload is invalid. Choose the file again and retry.');
    }
    if ($file !== null && (int)$file['size'] > 5 * 1024 * 1024) {
        vayuma_fail_produce_listing('The produce image must be 5 MB or smaller.');
    }

    if ($file !== null) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']);
        $allowedTypes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        if (!is_string($mime) || !isset($allowedTypes[$mime])) {
            vayuma_fail_produce_listing('Use a JPG, PNG, or WEBP image.');
        }

        $uploadDirectory = dirname(__DIR__) . '/uploads/produce/';
        if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
            error_log('Unable to create produce upload directory.');
            vayuma_fail_produce_listing('The image could not be saved right now. Please try again without the image or retry later.');
        }

        $filename = 'produce_' . $farmerId . '_' . bin2hex(random_bytes(12)) . '.' . $allowedTypes[$mime];
        $uploadedFile = $uploadDirectory . $filename;
        if (!move_uploaded_file($file['tmp_name'], $uploadedFile)) {
            vayuma_fail_produce_listing('The image could not be saved. Choose it again and retry.');
        }
        $imagePath = 'uploads/produce/' . $filename;
    }
}

// Extra gallery photos (mp_listing_images, spec §7.4): up to 4, same rules
// as the cover (JPG/PNG/WEBP, 5 MB each), stored under uploads/produce/.
$extraPhotos = [];
if (isset($_FILES['photos']) && is_array($_FILES['photos']) && is_array($_FILES['photos']['name'] ?? null)) {
    $phNames = $_FILES['photos']['name'];
    $phCount = count($phNames);
    if ($phCount > 4) {
        vayuma_fail_produce_listing('You can add at most 4 extra photos.');
    }
    $allowedExtra = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    $extraDir = dirname(__DIR__) . '/uploads/produce/';
    for ($pi = 0; $pi < $phCount; $pi++) {
        if ((int)($_FILES['photos']['error'][$pi] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ((int)($_FILES['photos']['error'][$pi] ?? -1) !== UPLOAD_ERR_OK) {
            vayuma_fail_produce_listing('One of the extra photos could not be uploaded. Choose the files again and retry.');
        }
        $phTmp = (string)($_FILES['photos']['tmp_name'][$pi] ?? '');
        $phSize = (int)($_FILES['photos']['size'][$pi] ?? 0);
        if ($phSize <= 0 || $phSize > 5 * 1024 * 1024) {
            vayuma_fail_produce_listing('Each extra photo must be 5 MB or smaller.');
        }
        if ($phTmp === '' || !is_uploaded_file($phTmp)) {
            vayuma_fail_produce_listing('The photo upload is invalid. Choose the files again and retry.');
        }
        $phInfo = new finfo(FILEINFO_MIME_TYPE);
        $phMime = (string)$phInfo->file($phTmp);
        if (!isset($allowedExtra[$phMime])) {
            vayuma_fail_produce_listing('Use a JPG, PNG, or WEBP image.');
        }
        if (!is_dir($extraDir) && !mkdir($extraDir, 0755, true) && !is_dir($extraDir)) {
            vayuma_fail_produce_listing('The photos could not be saved right now. Please try again.');
        }
        $phName = 'produce_' . $farmerId . '_' . bin2hex(random_bytes(12)) . '.' . $allowedExtra[$phMime];
        if (!move_uploaded_file($phTmp, $extraDir . $phName)) {
            vayuma_fail_produce_listing('The photos could not be saved. Choose them again and retry.');
        }
        $extraPhotos[] = 'uploads/produce/' . $phName;
    }
}

try {
    $stmt = $conn->prepare(
        "INSERT INTO produce_listings
            (farmer_id, produce_name, category, category_id, quantity, unit, price_per_unit,
             location, harvest_date, description, image, status" . ($spHasAvail ? ', availability' : '') . ")
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'available'" . ($spHasAvail ? ', ?' : '') . ")"
    );
    if (!$stmt) {
        throw new mysqli_sql_exception('Unable to prepare produce listing insert.');
    }

    $quantity = (float)$quantityInput;
    $pricePerUnit = (float)$priceInput;
    if ($spHasAvail) {
        $stmt->bind_param(
            'issidsdsssss',
            $farmerId,
            $produceName,
            $categoryName,
            $categoryId,
            $quantity,
            $unit,
            $pricePerUnit,
            $location,
            $harvestDate,
            $description,
            $imagePath,
            $availability
        );
    } else {
        $stmt->bind_param(
            'issidsdssss',
            $farmerId,
            $produceName,
            $categoryName,
            $categoryId,
            $quantity,
            $unit,
            $pricePerUnit,
            $location,
            $harvestDate,
            $description,
            $imagePath
        );
    }
    $stmt->execute();
    $newListingId = (int)$stmt->insert_id;
    $stmt->close();
} catch (mysqli_sql_exception $exception) {
    error_log('Produce listing insert failed: ' . $exception->getMessage());
    if ($uploadedFile !== null && is_file($uploadedFile)) {
        unlink($uploadedFile);
    }
    foreach ($extraPhotos as $extraRel) {
        $extraAbs = dirname(__DIR__) . '/' . $extraRel;
        if (is_file($extraAbs)) { unlink($extraAbs); }
    }
    vayuma_fail_produce_listing('Your listing could not be saved. Please review the details and try again.');
}

if ($extraPhotos) {
    try {
        $giStmt = $conn->prepare('INSERT INTO mp_listing_images (listing_id, image_url, thumb_url, sort_order) VALUES (?,?,?,?)');
        foreach ($extraPhotos as $giN => $giRel) {
            if (!$giStmt) { break; }
            $giStmt->bind_param('issi', $newListingId, $giRel, $giRel, $giN);
            $giStmt->execute();
        }
        if ($giStmt) { $giStmt->close(); }
    } catch (Throwable $e) {
        error_log('VAYUMA extra listing photos not indexed: ' . $e->getMessage());
    }
}

require_once __DIR__ . '/../lib/ai/events.php';
vayuma_ai_event_publish($conn, 'listing_created', (int)$_SESSION['user_id'], 'produce_listing', $newListingId, []);
$listOkBack = (string)($_POST['return_to'] ?? '');
if (preg_match('/^[a-zA-Z0-9._-]+\.php$/', $listOkBack)) {
    $_SESSION['drawer_flash'] = 'Listing published.';
    header('Location: ../' . $listOkBack);
    exit;
}
$_SESSION['produce_listing_success'] = true;
header('Location: ../my_produce.php');
exit;
