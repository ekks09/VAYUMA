<?php

session_start();
require_once __DIR__ . '/../includes/csrf.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !vayuma_csrf_valid()) {
    http_response_code(403);
    exit('Your session expired. Refresh the profile form and try again.');
}
require_once __DIR__ . '/../config/db.php';


/*
|--------------------------------------------------------------------------
| Check login
|--------------------------------------------------------------------------
*/

if (!isset($_SESSION["user_id"]) || ($_SESSION['logged_in'] ?? false) !== true) {

    header("Location: ../login.php");
    exit;

}

/* 2026-12-13 user report: profile saves white-screened when storage tables were
   missing ("fill details which can not save"). Every failure now lands on a
   clear page that points at Admin -> Database Setup. */
try {


/*
|--------------------------------------------------------------------------
| Only POST
|--------------------------------------------------------------------------
*/

if ($_SERVER["REQUEST_METHOD"] !== "POST") {

    header("Location: ../profile_setup.php");
    exit;

}


$user_id = $_SESSION["user_id"];

$role = $_POST["role"] ?? "";


/*
|--------------------------------------------------------------------------
| Allowed roles
|--------------------------------------------------------------------------
*/

$allowed_roles = [
    "farmer",
    "buyer",
    "consumer",
    "transport",
    "researcher",
    "extension_officer",
    "cooperative",
    "financial_institution"
];


if (!is_string($role) || !in_array($role, $allowed_roles, true)) {
    http_response_code(400); exit('Invalid VAYUMA role.');
}
$sessionRole = (string)($_SESSION['role'] ?? '');
if (($role === 'transport' ? 'transport_provider' : $role) !== $sessionRole) {
    http_response_code(403); exit('Access denied.');
}
// The legacy farmer insert cannot update existing profiles and can create duplicates.
if ($role === 'farmer') {
    http_response_code(410); exit('Please use the current farmer profile form.');
}


/*
|--------------------------------------------------------------------------
| Helper function
|--------------------------------------------------------------------------
*/

function post_value($name)
{
    return trim($_POST[$name] ?? "");
}


/*
|--------------------------------------------------------------------------
| FARMER
|--------------------------------------------------------------------------
*/

if ($role === "farmer") {

    $farm_name = post_value("farm_name");
    $county = post_value("county");
    $sub_county = post_value("sub_county");
    $farm_size = post_value("farm_size");
    $farm_size_unit = post_value("farm_size_unit");
    $farming_experience = post_value("farming_experience");
    $main_crops = post_value("main_crops");
    $soil_type = post_value("soil_type");
    $irrigation = post_value("irrigation");
    $farm_location = post_value("farm_location");


    if ($farm_name === "" || $county === "") {

        die("Please provide the farm name and county.");

    }


    $stmt = $conn->prepare(
        "INSERT INTO farmer_profiles
        (
            user_id,
            farm_name,
            county,
            sub_county,
            farm_size,
            farm_size_unit,
            farming_experience,
            main_crops,
            soil_type,
            irrigation,
            farm_location
        )
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );


    $stmt->bind_param(
        "isssdssssss",
        $user_id,
        $farm_name,
        $county,
        $sub_county,
        $farm_size,
        $farm_size_unit,
        $farming_experience,
        $main_crops,
        $soil_type,
        $irrigation,
        $farm_location
    );


    $stmt->execute();

    $stmt->close();

}


/*
|--------------------------------------------------------------------------
| BUYER
|--------------------------------------------------------------------------
*/

elseif ($role === "buyer") {

    $business_name = post_value("business_name");
    $business_type = post_value("business_type");
    $county = post_value("county");
    $location = post_value("location");
    $products_interested = post_value("products_interested");
    $expected_volume = post_value("expected_volume");
    $delivery_preference = post_value("delivery_preference");
    // Required NOT NULL columns (aligned with auth/save_buyer.php): the
    // legacy insert omitted them, so strict-mode TiDB rejected every save.
    $full_name = post_value("full_name");
    $buyer_type = post_value("buyer_type");
    $preferred_product = post_value("preferred_product");
    if ($preferred_product === "") {
        $preferred_product = $products_interested;
    }
    $payment_method = post_value("payment_method");


    if ($business_name === "" || $county === "" || $full_name === "" || $buyer_type === ""
        || $preferred_product === "" || $payment_method === "") {

        die("Please provide the business name, county, contact full name, buyer type, preferred product and payment method.");

    }


    $stmt = $conn->prepare(
        "INSERT INTO buyer_profiles
        (
            user_id,
            business_name,
            business_type,
            county,
            location,
            products_interested,
            expected_volume,
            delivery_preference,
            full_name,
            buyer_type,
            preferred_product,
            payment_method
        )
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );


    $stmt->bind_param(
        "isssssssssss",
        $user_id,
        $business_name,
        $business_type,
        $county,
        $location,
        $products_interested,
        $expected_volume,
        $delivery_preference,
        $full_name,
        $buyer_type,
        $preferred_product,
        $payment_method
    );


    $stmt->execute();

    $stmt->close();

}


/*
|--------------------------------------------------------------------------
| CONSUMER
|--------------------------------------------------------------------------
*/

elseif ($role === "consumer") {

    $county = post_value("county");
    $location = post_value("location");
    $favorite_products = post_value("favorite_products");
    $shopping_frequency = post_value("shopping_frequency");
    $preferred_delivery = post_value("preferred_delivery");
    // Required NOT NULL columns (aligned with auth/save_consumer.php).
    $full_name = post_value("full_name");
    $preferred_product = post_value("preferred_product");
    if ($preferred_product === "") {
        $preferred_product = $favorite_products;
    }
    $shopping_preference = post_value("shopping_preference");


    if ($county === "" || $full_name === "" || $preferred_product === "" || $shopping_preference === "") {

        die("Please provide your county, full name, preferred product and shopping preference.");

    }


    $stmt = $conn->prepare(
        "INSERT INTO consumer_profiles
        (
            user_id,
            county,
            location,
            favorite_products,
            shopping_frequency,
            preferred_delivery,
            full_name,
            preferred_product,
            shopping_preference
        )
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );


    $stmt->bind_param(
        "issssssss",
        $user_id,
        $county,
        $location,
        $favorite_products,
        $shopping_frequency,
        $preferred_delivery,
        $full_name,
        $preferred_product,
        $shopping_preference
    );


    $stmt->execute();

    $stmt->close();

}


/*
|--------------------------------------------------------------------------
| TRANSPORT
|--------------------------------------------------------------------------
*/

elseif ($role === "transport") {

    $business_name = post_value("business_name");
    $county = post_value("county");
    $vehicle_type = post_value("vehicle_type");
    $vehicle_capacity = post_value("vehicle_capacity");
    $registration_number = post_value("registration_number");
    $operating_area = post_value("operating_area");
    $service_type = post_value("service_type");
    // transport_profiles.phone is NOT NULL (aligned with auth/save_transport.php).
    $phone = post_value("phone");
    if ($phone === "") {
        $phone = (string)($_SESSION["phone"] ?? "");
    }


    if ($county === "" || $vehicle_type === "" || $phone === "") {

        die("Please provide county, vehicle type and a contact phone.");

    }


    $stmt = $conn->prepare(
        "INSERT INTO transport_profiles
        (
            user_id,
            business_name,
            county,
            vehicle_type,
            vehicle_capacity,
            registration_number,
            operating_area,
            service_type,
            phone
        )
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );


    $stmt->bind_param(
        "issssssss",
        $user_id,
        $business_name,
        $county,
        $vehicle_type,
        $vehicle_capacity,
        $registration_number,
        $operating_area,
        $service_type,
        $phone
    );


    $stmt->execute();

    $stmt->close();

}


/*
|--------------------------------------------------------------------------
| RESEARCHER
|--------------------------------------------------------------------------
*/

elseif ($role === "researcher") {

    $institution = post_value("institution");
    $specialization = post_value("specialization");
    $county = post_value("county");
    $research_area = post_value("research_area");
    $qualification = post_value("qualification");
    $bio = post_value("bio");


    if ($institution === "") {

        die("Please provide your institution.");

    }


    // researcher_profiles has no specialization/county columns; its location
    // column is NOT NULL (aligned with auth/save_researcher.php).
    $location = post_value("location");
    if ($location === "") {
        $location = $county;
    }
    if ($research_area === "") {
        $research_area = $specialization;
    }

    $stmt = $conn->prepare(
        "INSERT INTO researcher_profiles
        (
            user_id,
            institution,
            research_area,
            qualification,
            location,
            bio
        )
        VALUES (?, ?, ?, ?, ?, ?)"
    );


    $stmt->bind_param(
        "isssss",
        $user_id,
        $institution,
        $research_area,
        $qualification,
        $location,
        $bio
    );


    $stmt->execute();

    $stmt->close();

}


/*
|--------------------------------------------------------------------------
| EXTENSION OFFICER
|--------------------------------------------------------------------------
*/

elseif ($role === "extension_officer") {

    $organization = post_value("organization");
    $county = post_value("county");
    $sub_county = post_value("sub_county");
    $specialization = post_value("specialization");
    $years_experience = post_value("years_experience");
    $coverage_area = post_value("coverage_area");
    $qualification = post_value("qualification");


    if ($organization === "" || $county === "") {

        die("Please provide your organization and county.");

    }


    $stmt = $conn->prepare(
        "INSERT INTO extension_profiles
        (
            user_id,
            organization,
            county,
            sub_county,
            specialization,
            years_experience,
            coverage_area,
            qualification
        )
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
    );


    $stmt->bind_param(
        "issssiss",
        $user_id,
        $organization,
        $county,
        $sub_county,
        $specialization,
        $years_experience,
        $coverage_area,
        $qualification
    );


    $stmt->execute();

    $stmt->close();

}


/*
|--------------------------------------------------------------------------
| COOPERATIVE
|--------------------------------------------------------------------------
*/

elseif ($role === "cooperative") {

    $cooperative_name = post_value("cooperative_name");
    $registration_number = post_value("registration_number");
    $county = post_value("county");
    $location = post_value("location");
    $member_count = (int)post_value("member_count");
    $agricultural_focus = post_value("agricultural_focus");
    $main_products = post_value("main_products");
    // cooperative_profiles has no county/agricultural_focus/main_products
    // columns, and cooperative_type + contact_person are NOT NULL
    // (aligned with auth/save_cooperative.php). Legacy focus/products text
    // is preserved in description.
    $cooperative_type = post_value("cooperative_type");
    $contact_person = post_value("contact_person");
    if ($contact_person === "") {
        $contact_person = (string)($_SESSION["full_name"] ?? "");
    }
    $description = post_value("description");
    if ($description === "") {
        $description = trim($agricultural_focus . " " . $main_products);
    }
    if ($location === "") {
        $location = $county;
    }


    if ($cooperative_name === "" || $cooperative_type === "" || $location === "" || $contact_person === "") {

        die("Please provide cooperative name, cooperative type, location and a contact person.");

    }


    $stmt = $conn->prepare(
        "INSERT INTO cooperative_profiles
        (
            user_id,
            cooperative_name,
            registration_number,
            cooperative_type,
            location,
            member_count,
            contact_person,
            description
        )
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
    );


    $stmt->bind_param(
        "issssiss",
        $user_id,
        $cooperative_name,
        $registration_number,
        $cooperative_type,
        $location,
        $member_count,
        $contact_person,
        $description
    );


    $stmt->execute();

    $stmt->close();

}


/*
|--------------------------------------------------------------------------
| FINANCIAL INSTITUTION
|--------------------------------------------------------------------------
*/

elseif ($role === "financial_institution") {

    $institution_name = post_value("institution_name");
    $institution_type = post_value("institution_type");
    $county = post_value("county");
    $branch_location = post_value("branch_location");
    $agricultural_services = post_value("agricultural_services");
    $financing_types = post_value("financing_types");
    // financial_profiles has no county/branch_location/agricultural_services/
    // financing_types columns, and location + contact_person are NOT NULL
    // (aligned with auth/save_finance.php).
    $registration_number = post_value("registration_number");
    $location = post_value("location");
    if ($location === "") {
        $location = $branch_location !== "" ? $branch_location : $county;
    }
    $services = post_value("services");
    if ($services === "") {
        $services = $agricultural_services;
    }
    $description = post_value("description");
    if ($description === "") {
        $description = $financing_types;
    }
    $contact_person = post_value("contact_person");
    if ($contact_person === "") {
        $contact_person = (string)($_SESSION["full_name"] ?? "");
    }


    if ($institution_name === "" || $institution_type === "" || $location === "" || $contact_person === "") {

        die("Please provide the institution name, institution type, location and a contact person.");

    }


    $stmt = $conn->prepare(
        "INSERT INTO financial_profiles
        (
            user_id,
            institution_name,
            institution_type,
            registration_number,
            location,
            services,
            contact_person,
            description
        )
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
    );


    $stmt->bind_param(
        "isssssss",
        $user_id,
        $institution_name,
        $institution_type,
        $registration_number,
        $location,
        $services,
        $contact_person,
        $description
    );


    $stmt->execute();

    $stmt->close();

}


/*
|--------------------------------------------------------------------------
| Profile completed
|--------------------------------------------------------------------------
*/

$_SESSION["profile_completed"] = true;


/*
|--------------------------------------------------------------------------
| Next step
|--------------------------------------------------------------------------
*/

header("Location: ../complete.php");

exit;
} catch (Throwable $profileSaveError) {
    error_log('VAYUMA profile save failed: ' . $profileSaveError->getMessage());
    http_response_code(503);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Profile not saved</title></head><body style="font-family:system-ui;max-width:520px;margin:40px auto;padding:0 16px;color:#0B1210">';
    echo '<h1 style="font-size:20px">Your details were not saved</h1>';
    echo '<p>Profile storage is not ready on the database yet (a table or column is missing). Nothing you typed was lost — go back and try again after an administrator runs <strong>Admin &rarr; Database Setup</strong>.</p>';
    echo '<p><a href="../profile.php">Back to my profile</a></p></body></html>';
    exit;
}

?>