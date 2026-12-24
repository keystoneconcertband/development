<?php
session_start();
if (empty($_SESSION['book_csrf_token'])) {
    $_SESSION['book_csrf_token'] = bin2hex(random_bytes(32));
}
$bookCsrfToken = $_SESSION['book_csrf_token'];
$formCreatedAt = time();
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once 'includes/asset.php'; ?>
    <?php require_once 'includes/common_meta.php'; ?>
    <meta name="description"
        content="The Keystone Concert Band is always looking for new venues to play at. Can we play at your event?">

    <title>Book a concert - Keystone Concert Band</title>

    <?php require_once 'includes/common_css.php'; ?>
</head>

<body>
    <?php require_once 'includes/nav.php'; ?>
    <div class="container">
        <div class="row">
            <div class="col">
                <div class="bs-component">
                    <div class="jumbotron">
                        <h1 class="display-5">Book</h1>
                    </div>
                </div>
            </div>
        </div>
        <div class="row">
            <div class="col-lg-12">
                <div class="page-header">
                    <h2 class="border-bottom">Book a concert</h2>
                </div>
                <p>The Keystone Concert Band plays a wide variety of music and has performed in many different
                    locations—including the Pennsylvania State Capitol, retirement communities, church picnics,
                    community events, ice cream festivals, and weddings—in addition to our regular public concert
                    series.</p>
                <p>For more information on booking the Keystone Concert Band for your event, please
                    <a href="#contact-form">contact us using the form below</a> (you can also check our
                    <a href="/concerts.php">concerts page</a> for existing dates). Keep in mind that it is best to
                    reach out at least 3–6 months before your event, as our calendar often fills up to a year in
                    advance.</p>
                <h3 id="contact-form" class="border-bottom mt-4">Contact Us</h3>
                <div id="formAlert" class="alert d-none alert-dismissible fade show" role="alert"></div>
                <form class="row g-3" id="frmBook">
                    <div class="d-none" aria-hidden="true">
                        <label for="honeypot">Leave this field blank</label>
                        <input type="text" class="form-control" id="honeypot" name="honeypot" autocomplete="off"
                            tabindex="-1">
                    </div>
                    <input type="hidden" id="csrf_token" name="csrf_token" value="<?= htmlentities($bookCsrfToken, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" id="formCreatedAt" name="formCreatedAt" value="<?= htmlentities($formCreatedAt, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" id="jsCheck" name="jsCheck" value="">
                    <div class="col-lg-12">
                        If you are interested in booking the band, please share your contact information and event
                        details below so we can get back to you.<br>
                        <em>Fields marked with an * are required.</em>
                    </div>
                    <div class="col-md-6 col-lg-4">
                        <div class="form-floating mb-3">
                            <input type="text" class="form-control" id="txtName" name="txtName" placeholder="Name"
                                required>
                            <label for="txtName">* Name</label>
                            <div class="invalid-feedback">Please enter your name.</div>
                        </div>
                    </div>
                    <div class="col-md-6 col-lg-4">
                        <div class="form-floating mb-3">
                            <input type="tel" class="form-control" id="txtPhone" name="txtPhone"
                                placeholder="e.g., 717-555-1234" minlength="10" maxlength="20" required>
                            <label for="txtPhone">* Phone Number (e.g., 717-555-1234)</label>
                            <div class="invalid-feedback">Sorry, that phone number is invalid. Please enter a valid
                                10-digit phone number.</div>
                        </div>
                    </div>
                    <div class="col-md-12 col-lg-4">
                        <div class="form-floating mb-3">
                            <input type="email" class="form-control" id="txtEmail" name="txtEmail"
                                placeholder="name@example.com" required>
                            <label for="txtEmail">* Email Address</label>
                            <div class="invalid-feedback">Sorry, that email address is invalid. Please enter a valid
                                email address.</div>
                        </div>
                    </div>
                    <div class="col-lg-12">
                        <label for="txtComments" class="form-label mt-2">* Booking Information</label>
                        <textarea class="form-control" id="txtComments" name="txtComments" rows="4"
                            placeholder="Please include your event date, start time, location/venue, whether it is indoor or outdoor, and any seating or rain-date details."
                            required></textarea>
                        <div class="invalid-feedback">Please share your event details (date, time, location, etc.).</div>
                    </div>
                    <div class="col-12">
                        <button type="submit" class="btn btn-primary">Send Booking Request</button>
                    </div>
                </form>
            </div>
        </div>
        <?php require_once 'includes/footer.php'; ?>
    </div> <!-- /container -->

    <?php require_once 'includes/common_js.php'; ?>
    <script type="text/javascript" src="<?=asset('/assets/js/shared.js', $integrity)?>" integrity="<?= $integrity ?>" crossorigin="anonymous"></script>
    <script type="text/javascript" src="<?=asset('/assets/js/book.js', $integrity)?>" integrity="<?= $integrity ?>" crossorigin="anonymous" ></script>
</body>

</html>
