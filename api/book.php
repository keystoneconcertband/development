<?php
session_start();
# Booking form submission handler
require_once __DIR__ . '/../includes/class/kcbPublic.class.php';
$response = "";

function isValidEmailAddress($email) {
	$email = trim((string)$email);
	return $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

// Only allow POST requests
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	$book = new KCBPublic();
	$response = $book->validateFormSubmission($_REQUEST, 'book_csrf_token');

	if ($response === "") {
		$name = trim((string)($_REQUEST['txtName'] ?? ''));
		$phone = trim((string)($_REQUEST['txtPhone'] ?? ''));
		$email = trim((string)($_REQUEST['txtEmail'] ?? ''));
		$comments = trim((string)($_REQUEST['txtComments'] ?? ''));
		$phoneDigits = preg_replace('/\D/', '', $phone);

		if ($name === '') {
			$response = "Name is required.";
		} elseif ($phone === '' || strlen($phoneDigits) < 10) {
			$response = "Please enter a valid 10-digit phone number.";
		} elseif ($email === '') {
			$response = "Email is required.";
		} elseif (!isValidEmailAddress($email)) {
			$response = "Please enter a valid email address.";
		} elseif ($comments === '') {
			$response = "Booking information is required.";
		}
	}

	if ($response === "") {
		$response = $book->sendBookingRequestEmail($_REQUEST);
	}
}
else {
	$response = "invalid_request";
}

echo json_encode($response);
