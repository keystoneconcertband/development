<?php
session_start();
if (empty($_SESSION['join_csrf_token'])) {
    $_SESSION['join_csrf_token'] = bin2hex(random_bytes(32));
}
$joinCsrfToken = $_SESSION['join_csrf_token'];
$formCreatedAt = time();
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once 'includes/asset.php'; ?>
    <?php require_once 'includes/common_meta.php'; ?>
    <meta name="description" content="The Keystone Concert Band is always looking for new members! Will you join us?">

    <title>Join the band - Keystone Concert Band</title>

    <?php require_once 'includes/common_css.php'; ?>
</head>

<body>
    <?php require_once 'includes/nav.php'; ?>
    <div class="container">
        <div class="row">
            <div class="col">
                <div class="bs-component">
                    <div class="jumbotron">
                        <h1 class="display-5">Join</h1>
                    </div>
                </div>
            </div>
        </div>
        <div class="row">
            <div class="col-lg-12">
                <div class="page-header">
                    <h2 class="border-bottom">Join us</h2>
                </div>
                <p>The Keystone Concert Band is always looking for dependable wind and percussion musicians to join our
                    organization. We welcome all concert band instruments, with a current need for
                    <strong>clarinet, bass clarinet, euphonium, tuba, trombone, alto sax, baritone sax, trumpet, and
                        percussion</strong> to fill out our sections. Band members range from teens to folks in their
                    80s, with varying levels of experience—whether you play regularly or are picking your instrument
                    back up after years away. If you are interested in playing with us, jump down to our
                    <a href="#contact-form">contact form below</a>!
                </p>
                <p>
                    We rehearse each Wednesday at <a
                        href="https://www.google.com/maps?f=q&amp;hl=en&amp;geocode&amp;q=3700+Rutherford+St,+Harrisburg,+PA+17111+(Band+Practice+Facility)&amp;sll=40.260657,-76.827071&amp;sspn=0.005731,0.007821&amp;ie=UTF8&amp;t=h&amp;z=16&amp;iwloc=addr"
                        target="_blank" rel="noopener noreferrer">Good Shepherd Lutheran Church in Paxtang</a> from
                    7:00 PM until 9:00 PM, and we perform roughly 8–15 concerts per year. Musical selections vary widely
                    and include original wind band compositions, marches, movie scores, Broadway favorites, and popular
                    music medleys.
                </p>
                <h3 class="border-bottom mt-4">Frequently Asked Questions</h3>
                <ul>
                    <li class="mb-2"><strong>How often do you practice?</strong><br />
                        We rehearse weekly from early February through mid-December. We are off during the second half
                        of December and all of January.
                    </li>
                    <li class="mb-2"><strong>What time is practice and where is the location?</strong><br />
                        We rehearse Wednesdays from 7:00 PM to 9:00 PM. Please arrive about 15 minutes early to set up,
                        warm up, and prepare for practice. Rehearsal is in the downstairs community room of <a
                            href="https://www.google.com/maps?f=q&amp;hl=en&amp;geocode=&amp;q=3700+Rutherford+St,+Harrisburg,+PA+17111+(Band+Practice+Facility)&amp;sll=40.260657,-76.827071&amp;sspn=0.005731,0.007821&amp;ie=UTF8&amp;t=h&amp;z=16&amp;iwloc=addr"
                            target="_blank" rel="noopener noreferrer">Good Shepherd Lutheran Church</a> at 3700
                        Rutherford Street in the Paxtang area of Harrisburg.
                    </li>
                    <li class="mb-2"><strong>Where do I park for rehearsal?</strong><br />
                        You may park behind the church in the parking lot off Montour Street. There is also plenty of
                        on-street parking along Montour, Wilhelm, and Rutherford Streets.<br />
                        <img src="<?= asset('/assets/images/parking-good-shepherd.png') ?>" width="579"
                            class="img-fluid mt-2 rounded border"
                            alt="Parking map showing the lot behind Good Shepherd Lutheran Church off Montour Street and nearby street parking" />
                    </li>
                    <li class="mb-2"><strong>What do I need to bring?</strong><br />
                        Your instrument, a portable music stand, and any other equipment you need, such as mutes, reeds,
                        or sticks. Chairs and large percussion instruments are provided. Members are asked to keep the
                        area around their chairs clean and wipe up any water from the floor after rehearsal.
                    </li>
                    <li class="mb-2"><strong>During practice, is there a break?</strong><br />
                        Yes. We take a 10-minute break around 8:00 PM.
                    </li>
                    <li class="mb-2"><strong>Where do most of the concerts take place?</strong><br />
                        Almost all concerts take place in the greater Harrisburg region, including Hummelstown, Hershey,
                        New Cumberland, Mechanicsburg, Harrisburg, and Camp Hill. Check out our <a
                            href="/concerts.php">concerts and calendar page</a> to see our current concert schedule and
                        locations.
                    </li>
                    <li class="mb-2"><strong>Does it cost anything to join?</strong><br />
                        No. There are no membership dues or annual fees—we are a non-profit organization and rely on
                        donations and one or two annual fundraisers (participation is not required, though strongly
                        encouraged to help sustain the band). For performances, members purchase an official KCB polo
                        shirt ($25) and wear black or tan concert pants depending on the concert.
                    </li>
                    <li class="mb-2"><strong>Do I have to audition to join?</strong><br />
                        No formal audition is required—we just ask that you contact us via the form below before
                        attending so we know to expect you. Musicians should be comfortable playing at a high school
                        concert band level or above.
                    </li>
                    <li class="mb-2"><strong>Is there an age requirement?</strong><br />
                        With a few exceptions, we ask that younger members be at least in 9th grade. If you are in 7th
                        or 8th grade and are considering joining, we ask your school band director or private instructor
                        to provide us with a brief recommendation.
                    </li>
                </ul>
                <h3 id="contact-form" class="border-bottom mt-4">Contact Us</h3>
                <div id="formAlert" class="alert d-none alert-dismissible fade show" role="alert"></div>
                <form class="row g-3" id="frmJoin">
                    <div class="d-none" aria-hidden="true">
                        <label for="honeypot">Leave this field blank</label>
                        <input type="text" class="form-control" id="honeypot" name="honeypot" autocomplete="off"
                            tabindex="-1">
                    </div>
                    <input type="hidden" id="csrf_token" name="csrf_token" value="<?= htmlentities($joinCsrfToken, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" id="formCreatedAt" name="formCreatedAt" value="<?= htmlentities($formCreatedAt, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" id="jsCheck" name="jsCheck" value="">
                    <div class="col-lg-12">
                        If you are interested in joining the band, please fill out the form below with your contact
                        information and a band representative will follow up with rehearsal details.<br />
                        <em>Fields marked with an * are required.</em>
                    </div>
                    <div class="col-lg-6">
                        <div class="form-floating mb-3">
                            <input type="text" class="form-control" id="txtName" name="txtName" placeholder="Name"
                                required>
                            <label for="txtName">* Name</label>
                            <div class="invalid-feedback">Please enter your name.</div>
                        </div>
                    </div>
                    <div class="col-lg-6">
                        <div class="form-floating mb-3">
                            <input type="tel" class="form-control" id="txtPhone" name="txtPhone"
                                placeholder="e.g., 717-555-1234" minlength="10" maxlength="20" required>
                            <label for="txtPhone">* Phone Number (e.g., 717-555-1234)</label>
                            <div class="invalid-feedback">Sorry, that phone number is invalid. Please enter a valid
                                10-digit phone number.</div>
                        </div>
                    </div>
                    <div class="col-lg-6">
                        <div class="form-floating mb-3">
                            <input type="email" class="form-control" id="txtEmail" name="txtEmail"
                                placeholder="name@example.com" required>
                            <label for="txtEmail">* Email Address</label>
                            <div class="invalid-feedback">Sorry, that email address is invalid. Please enter a valid
                                email address.</div>
                        </div>
                    </div>
                    <div class="col-lg-6">
                        <div class="form-floating mb-3">
                            <input type="text" class="form-control" id="txtPlayLength" name="txtPlayLength"
                                placeholder="e.g., 8 years, or played in high school" required>
                            <label for="txtPlayLength">* How long have you been playing? (e.g., 8 years)</label>
                            <div class="invalid-feedback">Please share how long you have been playing.</div>
                        </div>
                    </div>
                    <div class="col-lg-12">
                        <div>
                            <span class="form-label mt-4">* Instrument(s) played</span>
                        </div>
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="checkbox" id="baritone" value="baritone"
                                name="chkInstrument[]">
                            <label class="form-check-label" for="baritone">
                                Baritone / Euphonium
                            </label>
                        </div>
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="checkbox" id="bassClarinet" value="bassClarinet"
                                name="chkInstrument[]">
                            <label class="form-check-label" for="bassClarinet">
                                Bass Clarinet
                            </label>
                        </div>
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="checkbox" id="bassoon" value="bassoon"
                                name="chkInstrument[]">
                            <label class="form-check-label" for="bassoon">
                                Bassoon
                            </label>
                        </div>
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="checkbox" id="clarinet" value="clarinet"
                                name="chkInstrument[]">
                            <label class="form-check-label" for="clarinet">
                                Clarinet
                            </label>
                        </div>
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="checkbox" id="flute" value="flute"
                                name="chkInstrument[]">
                            <label class="form-check-label" for="flute">
                                Flute
                            </label>
                        </div>
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="checkbox" id="frenchHorn" value="frenchHorn"
                                name="chkInstrument[]">
                            <label class="form-check-label" for="frenchHorn">
                                French Horn
                            </label>
                        </div>
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="checkbox" id="oboe" value="oboe"
                                name="chkInstrument[]">
                            <label class="form-check-label" for="oboe">
                                Oboe
                            </label>
                        </div>
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="checkbox" id="saxophone" value="saxophone"
                                name="chkInstrument[]">
                            <label class="form-check-label" for="saxophone">
                                Saxophone
                            </label>
                        </div>
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="checkbox" id="trombone" value="trombone"
                                name="chkInstrument[]">
                            <label class="form-check-label" for="trombone">
                                Trombone
                            </label>
                        </div>
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="checkbox" id="trumpet" value="trumpet"
                                name="chkInstrument[]">
                            <label class="form-check-label" for="trumpet">
                                Trumpet
                            </label>
                        </div>
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="checkbox" id="tuba" value="tuba"
                                name="chkInstrument[]">
                            <label class="form-check-label" for="tuba">
                                Tuba
                            </label>
                        </div>
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="checkbox" id="percussion" value="percussion"
                                name="chkInstrument[]">
                            <label class="form-check-label" for="percussion">
                                Percussion
                            </label>
                        </div>
                    </div>
                    <div class="col-lg-12">
                        <label for="txtComments" class="form-label mt-4">Additional Comments / Questions</label>
                        <textarea class="form-control" id="txtComments" name="txtComments" rows="3"></textarea>
                    </div>
                    <br />
                    <div class="col-12">
                        <button type="submit" class="btn btn-primary">Send Join Request</button>
                    </div>
                </form>
            </div>
        </div>
        <?php require_once 'includes/footer.php'; ?>
    </div> <!-- /container -->

    <?php require_once 'includes/common_js.php'; ?>
    <script type="text/javascript" src="<?=asset('/assets/js/shared.js', $integrity)?>" integrity="<?= $integrity ?>" crossorigin="anonymous"></script>
    <script type="text/javascript" src="<?=asset('/assets/js/join.js', $integrity)?>" integrity="<?= $integrity ?>" crossorigin="anonymous" ></script>
</body>

</html>
