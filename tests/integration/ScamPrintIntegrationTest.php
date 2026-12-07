<?php

use Carbure\Lib\ScamPrint;
use Carbure\Lib\Setting;
use Carbure\Resources\Bank;
use Carbure\Resources\Lab;
use Carbure\Resources\Transaction;

/**
 * Lab option ScamPrint: off by default, the referential downloaded at most once a day
 * and kept, the transactions flagged, the household notified (GET/PUT /lab, GET /lab/scamprint).
 */
class ScamPrintIntegrationTest extends DatabaseTestCase
{
    private int $calls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        @unlink((string)ScamPrint::$cacheFile);
        ScamPrint::reset();
        $this->calls = 0;
    }

    protected function tearDown(): void
    {
        putenv('CARBURE_SCAMPRINT_URL=http://127.0.0.1:1');
        parent::tearDown();
    }

    /**
     * The referential of the fixture (or another answer), counted
     */
    private function referential(?string $answer = null): Closure
    {
        return function () use ($answer) {
            $this->calls++;
            return $answer ?? file_get_contents(__DIR__ . '/../fixtures/scamprint/bsl-fr.yaml');
        };
    }

    private function addTransaction(string $label, int $type, float $amount): void
    {
        Carbure\Lib\Db::execute("INSERT INTO bank_transaction (uuid, date, rdate, type, label, category, amount, card, pointed, user)
            VALUES (?, ?, ?, ?, ?, 0, ?, '', 0, 1)", "sssisd", md5($label), $this->day(1), $this->day(1), $type, $label, $amount);
    }

    public function testOffByDefault()
    {
        $this->loginAs(self::ADMIN);
        $status = Lab::get()['scamprint'];
        $this->assertFalse($status['enabled']);
        $this->assertSame(0, $status['entries']);
        $this->assertNull($status['checked_at']);
        $this->assertSame(['enabled' => false, 'source' => ScamPrint::PAGE, 'resources' => []], Lab::scamprint());

        // Nothing flagged, nobody notified, nothing downloaded
        $this->addTransaction('PRLV SEPA COLLECT PLAN INT SL', 2, -5.99);
        $this->assertArrayNotHasKey('scam', Transaction::get()[0]);
        $this->assertSame(0, Bank::alertScams([['label' => 'PRLV SEPA COLLECT PLAN INT SL', 'type' => 2, 'amount' => -5.99]]));
        $this->assertFalse(ScamPrint::refresh($this->referential(), null, true));
        $this->assertSame(0, $this->calls);
    }

    public function testTurnedOnDownloadsAndFlags()
    {
        ScamPrint::setEnabled(true, $this->referential());
        $this->assertSame(1, $this->calls);
        $status = ScamPrint::status();
        $this->assertTrue($status['enabled']);
        $this->assertSame(15, $status['entries']);
        $this->assertSame('2026-10-15', $status['updated_at']);
        $this->assertNull($status['error']);
        $this->assertFileExists(ScamPrint::$cacheFile);

        $this->addTransaction('PRLV SEPA COLLECT PLAN INT SL', 2, -5.99);
        $this->addTransaction("CB L\\'EPICERIE", 7, -12.0);
        $this->loginAs(self::USER);
        $flagged = array_values(array_filter(Transaction::get(), fn($t) => isset($t['scam'])));
        $this->assertCount(1, $flagged);
        $this->assertSame('sepa-collect-plan-int', $flagged[0]['scam']['id']);
        $this->assertSame('sepa-collect-plan-int', Transaction::search('COLLECT')[0]['scam']['id']);
        $this->assertCount(4, Lab::scamprint()['resources']);

        // Read again from the cache in another request
        ScamPrint::reset();
        $this->assertSame('cb-konipay', ScamPrint::match('KONIPAY', 7, -1.0)['id']);

        // Turned off: nothing flagged any more, the referential kept for later
        ScamPrint::setEnabled(false);
        $this->assertNull(ScamPrint::match('KONIPAY', 7, -1.0));
        $this->assertSame(15, ScamPrint::status()['entries']);
    }

    public function testDownloadedOnceADayAndAFailureKeepsTheList()
    {
        $now = strtotime('2026-11-01 10:00:00');
        Setting::set(ScamPrint::SETTING, '1');
        $this->assertTrue(ScamPrint::refresh($this->referential(), $now));
        $this->assertFalse(ScamPrint::refresh($this->referential(), $now + 3600));
        $this->assertSame(1, $this->calls);

        // A day later: asked again; an invalid answer keeps the previous referential
        $this->assertFalse(ScamPrint::refresh($this->referential("entries: [1, 2"), $now + ScamPrint::INTERVAL));
        $this->assertSame(2, $this->calls);
        $status = ScamPrint::status();
        $this->assertSame(15, $status['entries']);
        $this->assertSame('YAML: expected "," or "]"', $status['error']);
        $this->assertSame('2026-11-02 10:00:00', $status['checked_at']);

        // Unreachable (the HTTP call of the tests): the error is kept too
        $this->assertFalse(ScamPrint::refresh(null, null, true));
        $this->assertSame('the referential cannot be downloaded', ScamPrint::status()['error']);

        // A valid answer clears the error
        $this->assertTrue(ScamPrint::refresh($this->referential(), null, true));
        $this->assertNull(ScamPrint::status()['error']);
    }

    public function testDownloadedFromTheUrl()
    {
        putenv('CARBURE_SCAMPRINT_URL=file://' . realpath(__DIR__ . '/../fixtures/scamprint/bsl-fr.yaml'));
        $this->loginAs(self::ADMIN);
        $status = Lab::update('true')['scamprint'];
        $this->assertTrue($status['enabled']);
        $this->assertSame(15, $status['entries']);
        // Nothing sent: nothing changed
        $this->assertTrue(Lab::update(null)['scamprint']['enabled']);
        $this->assertFalse(Lab::update('0')['scamprint']['enabled']);
    }

    public function testOnlyAdministratorsChangeTheLab()
    {
        $this->loginAs(self::USER);
        $this->assertAdminOnly(['GET /lab', 'PUT /lab']);
        $body = json_decode($this->callRoute('GET', '/lab/scamprint'), true);
        $this->assertFalse($body['enabled']);
    }

    public function testTheHouseholdIsNotifiedOfAFlaggedTransaction()
    {
        ScamPrint::setEnabled(true, $this->referential());
        $sent = Bank::alertScams([
            ['label' => 'PRLV SEPA COLLECT PLAN INT SL', 'type' => 2, 'amount' => -5.99, 'date' => '2026-10-15'],
            ['label' => 'PRLV SEPA EDF', 'type' => 2, 'amount' => -50.0],
        ]);
        // Every user (push by default), for the flagged transaction only
        $this->assertSame(3, $sent);
        // Pushed to the device of the administrator, in French
        $requests = FakePushRelay::requests();
        $this->assertCount(1, $requests);
        $this->assertStringContainsString('Libellé signalé comme arnaque, à vérifier', json_encode($requests, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('PRLV SEPA COLLECT PLAN INT SL', json_encode($requests, JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, Bank::alertScams([]));
    }
}
