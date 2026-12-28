<?php
declare(strict_types=1);

namespace KCB\Tests\Unit;

use KcbBase;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class KcbBaseTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $originalEnv = [];
    /** @var array<string, mixed> */
    private array $originalServer = [];

    protected function setUp(): void
    {
        $keys = [
            'APPSETTING_WEBMASTER_EMAIL',
            'WEBMASTER_EMAIL',
            'APPSETTING_BAND_DIRECTOR_EMAIL',
            'BAND_DIRECTOR_EMAIL',
            'WEBSITE_SITE_NAME',
            'APPSETTING_WEBSITE_SITE_NAME',
            'APPSETTING_SITE_URL',
            'SITE_URL',
            'APPSETTING_BREVO_USERNAME',
        ];
        foreach ($keys as $key) {
            $this->originalEnv[$key] = getenv($key);
        }
        $this->originalServer = $_SERVER;
        $_SERVER['SERVER_NAME'] = 'localhost';
        $_SERVER['HTTP_HOST'] = 'localhost:8080';
        unset($_SERVER['HTTPS']);
    }

    protected function tearDown(): void
    {
        foreach ($this->originalEnv as $key => $val) {
            if ($val === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $val);
            }
        }
        $_SERVER = $this->originalServer;
    }

    public function testDefaultAndOverriddenNotificationEmails(): void
    {
        putenv('APPSETTING_WEBMASTER_EMAIL');
        putenv('WEBMASTER_EMAIL');
        putenv('APPSETTING_BAND_DIRECTOR_EMAIL');
        putenv('BAND_DIRECTOR_EMAIL');

        $this->assertSame('webmaster@keystoneconcertband.com', KcbBase::getWebmasterEmail());
        // Band director email is intentionally empty outside the main production site
        $this->assertSame('', KcbBase::getBandDirectorEmail());

        $_SERVER['HTTP_HOST'] = 'www.keystoneconcertband.com';
        $_SERVER['SERVER_NAME'] = 'www.keystoneconcertband.com';
        $this->assertSame('kcbmaestro@hotmail.com', KcbBase::getBandDirectorEmail());

        putenv('APPSETTING_WEBMASTER_EMAIL=custom-webmaster@example.org');
        putenv('APPSETTING_BAND_DIRECTOR_EMAIL=custom-director@example.org');

        $this->assertSame('custom-webmaster@example.org', KcbBase::getWebmasterEmail());
        $this->assertSame('custom-director@example.org', KcbBase::getBandDirectorEmail());
    }

    public function testIsMainProductionSiteDetectsProdVsDev(): void
    {
        $_SERVER['HTTP_HOST'] = 'dev.keystoneconcertband.com';
        $this->assertFalse(KcbBase::isMainProductionSite());

        $_SERVER['HTTP_HOST'] = 'www.keystoneconcertband.com';
        $this->assertTrue(KcbBase::isMainProductionSite());

        // CLI fallback via Azure WEBSITE_SITE_NAME when no HTTP host is set
        unset($_SERVER['HTTP_HOST'], $_SERVER['SERVER_NAME']);
        putenv('WEBSITE_SITE_NAME=webserver-dev');
        putenv('APPSETTING_WEBSITE_SITE_NAME');
        putenv('APPSETTING_SITE_URL');
        putenv('SITE_URL');
        $this->assertFalse(KcbBase::isMainProductionSite());

        putenv('WEBSITE_SITE_NAME=webserver-prod');
        $this->assertTrue(KcbBase::isMainProductionSite());
    }

    public function testGetSiteBaseUrlAndOverviewHtml(): void
    {
        putenv('APPSETTING_SITE_URL=https://www.keystoneconcertband.com/');
        $this->assertSame('https://www.keystoneconcertband.com', KcbBase::getSiteBaseUrl());

        $html = KcbBase::buildBandSiteOverviewHtml('https://www.keystoneconcertband.com');
        $this->assertStringContainsString('https://www.keystoneconcertband.com', $html);
        $this->assertStringContainsString('Keystone Concert Band', $html);
    }

    public function testParseEmailAddressesFiltersInvalidAndDuplicates(): void
    {
        $kcb = new KcbBase(false);
        $method = new ReflectionMethod(KcbBase::class, 'parseEmailAddresses');

        $parsed = $method->invoke($kcb, 'alice@example.org, bob@example.org; alice@example.org, Alice <bad@example.org>, not-an-email');
        $this->assertSame(['alice@example.org', 'bob@example.org'], $parsed);
    }

    public function testSendEmailSimulatesOnLocalhostWithoutBrevoCredentials(): void
    {
        putenv('APPSETTING_BREVO_USERNAME');
        $_SERVER['SERVER_NAME'] = 'localhost';

        $kcb = new KcbBase(false);
        $result = $kcb->sendEmail('recipient@example.org', '<p>Hello</p>', 'Test Subject');

        $this->assertTrue($result);
    }
}
