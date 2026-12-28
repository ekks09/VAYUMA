<?php
session_start();
require_once __DIR__ . '/../includes/language.php';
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
    $isSw = function_exists('vayuma_lang_is_sw') && vayuma_lang_is_sw();
    $translations = [
        'Your session expired. Refresh the form and try again.' => 'Kipindi chako kimeisha. Pakia upya fomu ujaribu tena.',
        'Add a location so buyers know where the produce is — your farm county can be saved in Farm Setup.' => 'Weka eneo ili wanunuzi wajue bidhaa ilipo. Unaweza kuhifadhi kaunti ya shamba kwenye Mipangilio ya Shamba.',
        'Complete all required fields before publishing your listing.' => 'Jaza sehemu zote zinazohitajika kabla ya kuchapisha tangazo.',
        'Enter a quantity greater than zero with no more than two decimal places.' => 'Weka kiasi zaidi ya sifuri chenye hadi nafasi mbili za desimali.',
        'Enter a valid price with no more than two decimal places.' => 'Weka bei sahihi yenye hadi nafasi mbili za desimali.',
        'Choose a valid harvest date.' => 'Chagua tarehe sahihi ya mavuno.',
        'Choose an active produce category.' => 'Chagua aina ya zao inayopatikana.',
        'We could not verify the selected category. Please try again.' => 'Hatukuweza kuthibitisha aina ya zao. Tafadhali jaribu tena.',
        'The image upload is invalid. Choose the file again and retry.' => 'Picha si sahihi. Chagua faili tena ujaribu.',
        'The image could not be uploaded. Choose it again and retry.' => 'Picha haikuweza kupakiwa. Chagua tena ujaribu.',
        'The produce image must be 5 MB or smaller.' => 'Picha ya zao lazima iwe MB 5 au ndogo zaidi.',
        'Use a JPG, PNG, or WEBP image.' => 'Tumia picha ya JPG, PNG au WEBP.',
        'The image could not be saved right now. Please try again without the image or retry later.' => 'Picha haikuweza kuhifadhiwa sasa. Jaribu tena bila picha au ujaribu baadaye.',
        'The image could not be saved. Choose it again and retry.' => 'Picha haikuweza kuhifadhiwa. Chagua tena ujaribu.',
        'That listing was not found on your account.' => 'Tangazo hilo halikupatikana kwenye akaunti yako.',
        'Your listing could not be saved. Please review the details and try again.' => 'Tangazo halikuweza kuhifadhiwa. Kagua taarifa ujaribu tena.'
    ];
    if ($isSw && isset($translations[$message])) $message = $translations[$message];
    $_SESSION['produce_listing_old'] = [
        'produce_name' => is_string($_POST['produce_name'] ?? null) ? mb_substr(trim($_POST['produce_name']), 0, 100) : '',
        'category_id' => is_string($_POST['category_id'] ?? null) ? mb_substr(trim($_POST['category_id']), 0, 12) : '',
        'quantity' => is_string($_POST['quantity'] ?? null) ? mb_substr(trim($_POST['quantity']), 0, 16) : '',
        'unit' => is_string($_POST['unit'] ?? null) ? mb_substr(trim($_POST['unit']), 0, 40) : '',
        'price_per_unit' => is_string($_POST['price_per_unit'] ?? null) ? mb_substr(trim($_POST['price_per_unit']), 0, 16) : '',
        'location' => is_string($_POST['location'] ?? null) ? mb_substr(trim($_POST['location']), 0, 100) : '',
        'description' => is_string($_POST['description'] ?? null) ? mb_substr(trim($_POST['description']), 0, 1000) : '',
        'delivery_option' => is_string($_POST['delivery_option'] ?? null) ? mb_substr(trim($_POST['delivery_option']), 0, 20) : 'pickup',
        'listing_id' => is_string($_POST['listing_id'] ?? null) ? mb_substr(trim($_POST['listing_id']), 0, 12) : '',
    ];
    $listBack = (string)($_POST['return_to'] ?? '');
    if (preg_match('/^[a-zA-Z0-9._-]+\.php$/', $listBack)) {
        $_SESSION['drawer_error'] = $message;
        header('Location: ../' . $listBack);
        exit;
    }
    $_SESSION['produce_listing_error'] = $message;
    $listingId = filter_var($_POST['listing_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    header('Location: ../add_produce.php' . ($listingId !== false && $listingId !== null ? '?edit=' . (int)$listingId : ''));
    exit;
}

if (!vayuma_csrf_valid()) {
    vayuma_fail_produce_listing('Your session expired. Refresh the form and try again.');
}

require_once __DIR__ . '/../lib/farmer_verification.php';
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
$harvestDate = null; // no longer requested; retain legacy column compatibility.
try {
    $harvestColumn = $conn->query("SHOW COLUMNS FROM produce_listings LIKE 'harvest_date'");
    if ($harvestColumn && ($harvestMeta = $harvestColumn->fetch_assoc()) && strtoupper((string)($harvestMeta['Null'] ?? 'YES')) === 'NO') {
        $harvestDate = date('Y-m-d');
    }
    if ($harvestColumn) $harvestColumn->close();
} catch (Throwable $e) {
    // Nullable is the safe default when metadata is not available.
}
$description = mb_substr($postString('description'), 0, 1000);
$deliveryOption = $postString('delivery_option');
if (!in_array($deliveryOption, ['pickup', 'delivery'], true)) $deliveryOption = 'pickup';
if ($deliveryOption === 'delivery') $description = '[Delivery: can deliver]' . ($description !== '' ? "\n" . $description : '');
$availability = $postString('availability');
$availabilityWasPosted = in_array($availability, ['ready', 'preharvest', 'bulk'], true);
if (!$availabilityWasPosted) $availability = 'ready';
/* Availability column is optional until its migration runs (spec §4.1). */
$spHasAvail = false;
try {
    $spRes = $conn->query("SHOW COLUMNS FROM produce_listings LIKE 'availability'");
    if ($spRes) { $spHasAvail = $spRes->num_rows > 0; $spRes->close(); }
} catch (Throwable $e) { $spHasAvail = false; }

/* ── Edit mode: a positive listing_id switches this POST to an owner-only
   update of an existing listing instead of a fresh insert. ── */
$editListingId = filter_var($_POST['listing_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$isListingUpdate = $editListingId !== false && $editListingId !== null;
$listingWasUpdated = false;

/* Location stays a one-tap answer: when the farmer clears the pre-filled
   field, fall back to the county on their active farm, then their profile
   location. Only stop the farmer when the account has no location at all. */
if ($location === '') {
    try {
        $locStmt = $conn->prepare("SELECT fl.county_name FROM farms f INNER JOIN farm_locations fl ON fl.farm_id = f.id WHERE f.user_id = ? AND f.status = 'active' AND fl.county_name <> '' ORDER BY f.id ASC LIMIT 1");
        if ($locStmt) {
            $locStmt->bind_param('i', $farmerId);
            if ($locStmt->execute()) {
                $location = mb_substr(trim((string)($locStmt->get_result()->fetch_assoc()['county_name'] ?? '')), 0, 100);
            }
            $locStmt->close();
        }
        if ($location === '') {
            $profStmt = $conn->prepare("SELECT location FROM stakeholder_profiles WHERE user_id = ? AND location IS NOT NULL AND location <> '' LIMIT 1");
            if ($profStmt) {
                $profStmt->bind_param('i', $farmerId);
                if ($profStmt->execute()) {
                    $location = mb_substr(trim((string)($profStmt->get_result()->fetch_assoc()['location'] ?? '')), 0, 100);
                }
                $profStmt->close();
            }
        }
    } catch (Throwable $e) {
        error_log('Listing location fallback failed: ' . $e->getMessage());
    }
}

if ($produceName === '' || $categoryId === false || $categoryId === null || $quantityInput === '' || $unit === '' || $priceInput === '' || $location === '') {
    vayuma_fail_produce_listing($location === ''
        ? 'Add a location so buyers know where the produce is — your farm county can be saved in Farm Setup.'
        : 'Complete all required fields before publishing your listing.');
}

if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $quantityInput) || (float)$quantityInput <= 0) {
    vayuma_fail_produce_listing('Enter a quantity greater than zero with no more than two decimal places.');
}

if (!preg_match('/^\d{1,10}(?:\.\d{1,2})?$/', $priceInput) || (float)$priceInput <= 0) {
    vayuma_fail_produce_listing('Enter a valid price with no more than two decimal places.');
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

$listingTxActive = false;
try {
    if ($isListingUpdate) {
        /* Owner-only listing update under a row lock. Photos stay as they are
           unless a new main image is uploaded (COALESCE keeps the old one
           otherwise); gallery photos are appended after the transaction with
           the 4-photo cap measured against what already exists. */
        $conn->begin_transaction();
        $listingTxActive = true;
        $lockSql = 'SELECT id, image' . ($spHasAvail ? ', availability' : '') . ' FROM produce_listings WHERE id = ? AND farmer_id = ? LIMIT 1 FOR UPDATE';
        $lockStmt = $conn->prepare($lockSql);
        if (!$lockStmt) {
            throw new mysqli_sql_exception('Unable to lock the listing for update.');
        }
        $lockStmt->bind_param('ii', $editListingId, $farmerId);
        $lockStmt->execute();
        $existingListing = $lockStmt->get_result()->fetch_assoc();
        $lockStmt->close();
        if (!$existingListing) {
            if ($listingTxActive) { $conn->rollback(); $listingTxActive = false; }
            vayuma_fail_produce_listing('That listing was not found on your account.');
        }
        if ($spHasAvail && !$availabilityWasPosted) {
            $existingAvailability = (string)($existingListing['availability'] ?? 'ready');
            if (in_array($existingAvailability, ['ready', 'preharvest', 'bulk'], true)) $availability = $existingAvailability;
        }
        if ($extraPhotos) {
            $cntStmt = $conn->prepare('SELECT COUNT(*) AS n FROM mp_listing_images WHERE listing_id = ?');
            $existingExtra = 0;
            if ($cntStmt) {
                $cntStmt->bind_param('i', $editListingId);
                $cntStmt->execute();
                $existingExtra = (int)($cntStmt->get_result()->fetch_assoc()['n'] ?? 0);
                $cntStmt->close();
            }
            if ($existingExtra + count($extraPhotos) > 4) {
                if ($listingTxActive) { $conn->rollback(); $listingTxActive = false; }
                foreach ($extraPhotos as $extraRel) {
                    $extraAbs = dirname(__DIR__) . '/' . $extraRel;
                    if (is_file($extraAbs)) { unlink($extraAbs); }
                }
                vayuma_fail_produce_listing('A listing can hold at most 4 gallery photos — remove one first or upload fewer.');
            }
        }
        $quantity = (float)$quantityInput;
        $pricePerUnit = (float)$priceInput;
        $updSql = "UPDATE produce_listings
                SET produce_name = ?, category = ?, category_id = ?, quantity = ?, unit = ?, price_per_unit = ?,
                    location = ?, harvest_date = ?, description = ?, image = COALESCE(?, image), status = 'available'"
                . ($spHasAvail ? ', availability = ?' : '') . "
                WHERE id = ? AND farmer_id = ?";
        $updStmt = $conn->prepare($updSql);
        if (!$updStmt) {
            throw new mysqli_sql_exception('Unable to prepare produce listing update.');
        }
        $oldImageRel = trim((string)($existingListing['image'] ?? ''));
        $newImageForBind = $imagePath; // null keeps the existing photo via COALESCE
        if ($spHasAvail) {
            $updStmt->bind_param(
                'ssidsdsss' . 's' . 'sii',
                $produceName,
                $categoryName,
                $categoryId,
                $quantity,
                $unit,
                $pricePerUnit,
                $location,
                $harvestDate,
                $description,
                $newImageForBind,
                $availability,
                $editListingId,
                $farmerId
            );
        } else {
            $updStmt->bind_param(
                'ssidsdsss' . 'ii',
                $produceName,
                $categoryName,
                $categoryId,
                $quantity,
                $unit,
                $pricePerUnit,
                $location,
                $harvestDate,
                $description,
                $newImageForBind,
                $editListingId,
                $farmerId
            );
        }
        if (!$updStmt->execute()) {
            $updStmt->close();
            throw new mysqli_sql_exception('Produce listing update failed.');
        }
        $updStmt->close();
        $conn->commit();
        $listingTxActive = false;
        // Old cover file is removed only after a successful commit.
        if ($imagePath !== null && $oldImageRel !== '' && $oldImageRel !== $imagePath) {
            $oldAbs = dirname(__DIR__) . '/' . $oldImageRel;
            if (is_file($oldAbs)) { @unlink($oldAbs); }
        }
        $newListingId = $editListingId;
        $listingWasUpdated = true;
    } else {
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
    }
} catch (mysqli_sql_exception $exception) {
    if ($listingTxActive) {
        try { $conn->rollback(); } catch (Throwable $ignored) { /* already rolled back */ }
        $listingTxActive = false;
    }
    error_log('Produce listing save failed: ' . $exception->getMessage());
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

if (!$listingWasUpdated) {
    try {
        require_once __DIR__ . '/../lib/market_orders.php';
        $buyerRecipients = $conn->prepare("SELECT id FROM users WHERE LOWER(role) IN ('buyer','consumer','retailer','manufacturer','cooperative') AND id <> ? ORDER BY id DESC LIMIT 100");
        if ($buyerRecipients) {
            $buyerRecipients->bind_param('i', $farmerId);
            $buyerRecipients->execute();
            $recipientResult = $buyerRecipients->get_result();
            $freshMessage = 'Fresh listing: ' . $produceName . ' in ' . $location . ' — KES ' . number_format((float)$priceInput, 2);
            while ($recipient = $recipientResult->fetch_assoc()) {
                vayuma_mo_notify($conn, (int)$recipient['id'], 'new_listing', $freshMessage, 'market_connect.php?search=' . rawurlencode($produceName));
            }
            $buyerRecipients->close();
        }
    } catch (Throwable $e) {
        error_log('VAYUMA new listing notifications unavailable.');
    }
}

require_once __DIR__ . '/../lib/ai/events.php';
vayuma_ai_event_publish($conn, $listingWasUpdated ? 'listing_updated' : 'listing_created', (int)$_SESSION['user_id'], 'produce_listing', $newListingId, []);
$listOkBack = (string)($_POST['return_to'] ?? '');
if (!$listingWasUpdated && preg_match('/^[a-zA-Z0-9._-]+\.php$/', $listOkBack)) {
    $_SESSION['drawer_flash'] = 'Listing published.';
    header('Location: ../' . $listOkBack);
    exit;
}
if ($listingWasUpdated) {
    $_SESSION['produce_listing_notice'] = 'Listing updated. Buyers see the new details immediately.';
} else {
    $_SESSION['produce_listing_success'] = true;
}
header('Location: ../my_produce.php');
exit;
