<?php

use Carbure\Lib\Config;
use Carbure\Resources\TrustedBrowser;
use PHPUnit\Framework\TestCase;

/**
 * When the cookies are Secure (#559): over HTTPS, and by the https public address only
 * when the request was sent to its host, so that the portal opened over plain HTTP on
 * the local network keeps its session.
 */
class TrustedBrowserHttpsTest extends TestCase
{
    private array $server;
    private mixed $publicUrl;

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        $this->publicUrl = Config::has('public_url') ? Config::get('public_url') : null;
        unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['HTTP_X_FORWARDED_HOST'], $_SERVER['HTTP_HOST']);
        Config::set('public_url', '');
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        Config::set('public_url', $this->publicUrl ?? '');
    }

    public function testPlainHttpWithoutPublicAddressIsNotSecure()
    {
        $_SERVER['HTTP_HOST'] = '192.168.1.10:8080';
        $this->assertFalse(TrustedBrowser::isHttps());
    }

    public function testHttpsRequestIsSecure()
    {
        $_SERVER['HTTPS'] = 'on';
        $this->assertTrue(TrustedBrowser::isHttps());
        $_SERVER['HTTPS'] = 'off';
        $this->assertFalse(TrustedBrowser::isHttps());
    }

    public function testForwardedProtoIsSecure()
    {
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'HTTPS';
        $this->assertTrue(TrustedBrowser::isHttps());
    }

    public function testLocalNetworkOverHttpIsNotSecureEvenWithAnHttpsPublicAddress()
    {
        Config::set('public_url', 'https://carbure.example.org');
        $_SERVER['HTTP_HOST'] = '192.168.1.10:8080';
        $this->assertFalse(TrustedBrowser::isHttps());
    }

    public function testPublicHostIsSecureBehindAProxyWithoutForwardedProto()
    {
        Config::set('public_url', 'https://Carbure.example.org/');
        $_SERVER['HTTP_HOST'] = 'carbure.example.org';
        $this->assertTrue(TrustedBrowser::isHttps());
        $_SERVER['HTTP_HOST'] = 'carbure.example.org:443';
        $this->assertTrue(TrustedBrowser::isHttps());
    }

    public function testForwardedHostWinsOverHost()
    {
        Config::set('public_url', 'https://carbure.example.org');
        $_SERVER['HTTP_HOST'] = 'carbure:80';
        $_SERVER['HTTP_X_FORWARDED_HOST'] = 'carbure.example.org, proxy.lan';
        $this->assertTrue(TrustedBrowser::isHttps());
    }

    public function testHttpPublicAddressIsNotSecure()
    {
        Config::set('public_url', 'http://carbure.example.org');
        $_SERVER['HTTP_HOST'] = 'carbure.example.org';
        $this->assertFalse(TrustedBrowser::isHttps());
    }

    public function testIpv6Host()
    {
        Config::set('public_url', 'https://[2001:db8::1]');
        $_SERVER['HTTP_HOST'] = '[2001:db8::1]:8443';
        $this->assertTrue(TrustedBrowser::isHttps());
    }
}
