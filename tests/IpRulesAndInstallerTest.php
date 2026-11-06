<?php
declare(strict_types=1);

namespace Tests;

use M2\Config;
use M2\Http\Request;
use M2\Installer;
use M2\IpRules;
use PHPUnit\Framework\TestCase;

final class IpRulesAndInstallerTest extends TestCase
{
    public function testIpRulesParseAndFilter(): void
    {
        $input = "192.168.1.1\n# Comment\n10.0.0.0/8\n\ninvalid_ip\n::1";
        $parsed = IpRules::parse($input, false);
        $this->assertCount(3, $parsed);
        $this->assertSame('192.168.1.1', $parsed[0]);
        $this->assertSame('10.0.0.0/8', $parsed[1]);
        $this->assertSame('::1', $parsed[2]);
    }

    public function testIpRulesMatching(): void
    {
        $rules = ['10.0.0.0/8', '192.168.1.50', '2001:db8::/32'];
        $this->assertTrue(IpRules::allowed('10.5.20.1', $rules));
        $this->assertTrue(IpRules::allowed('192.168.1.50', $rules));
        $this->assertFalse(IpRules::allowed('192.168.1.51', $rules));
        $this->assertFalse(IpRules::allowed('172.16.0.1', $rules));
    }

    public function testInstallerIpRestrictions(): void
    {
        $this->assertTrue(Installer::isAllowedInstallerIp('127.0.0.1'));
        $this->assertTrue(Installer::isAllowedInstallerIp('::1'));
        $this->assertTrue(Installer::isAllowedInstallerIp('192.168.1.100'));
        $this->assertTrue(Installer::isAllowedInstallerIp('10.0.1.5'));
        $this->assertTrue(Installer::isAllowedInstallerIp('172.20.5.1'));

        // Public IPs blocked by default
        $this->assertFalse(Installer::isAllowedInstallerIp('8.8.8.8'));
        $this->assertFalse(Installer::isAllowedInstallerIp('203.0.113.195'));
    }

    public function testRequestIpProxyHandling(): void
    {
        $_SERVER['REMOTE_ADDR'] = '198.51.100.10';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4, 203.0.113.50';

        // When trust_proxy is false, REMOTE_ADDR is returned
        $this->assertSame('198.51.100.10', Request::ip());

        // trust_proxy alone is not enough: the request must really come from a trusted proxy,
        // otherwise anyone could spoof X-Forwarded-For and bypass the IP allowlist.
        Config::set('trust_proxy', true);
        Config::set('trust_proxy_ips', []);
        $this->assertSame('198.51.100.10', Request::ip());

        // Once that proxy is trusted, the rightmost forwarded IP is preferred
        Config::set('trust_proxy_ips', ['198.51.100.0/24']);
        $this->assertSame('203.0.113.50', Request::ip());

        // When trust_proxy_header is set (e.g. CF-Connecting-IP)
        Config::set('trust_proxy_header', 'CF-Connecting-IP');
        $_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.99';
        $this->assertSame('198.51.100.99', Request::ip());

        // A request from an untrusted address ignores every proxy header
        $_SERVER['REMOTE_ADDR'] = '203.0.113.200';
        $this->assertSame('203.0.113.200', Request::ip());

        // Empty list falls back to loopback / private ranges (reverse proxy on the same host)
        Config::set('trust_proxy_ips', []);
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $this->assertSame('198.51.100.99', Request::ip());

        // Reset
        Config::set('trust_proxy', false);
        Config::set('trust_proxy_header', null);
        Config::set('trust_proxy_ips', []);
        unset($_SERVER['HTTP_CF_CONNECTING_IP'], $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['REMOTE_ADDR']);
    }
}
