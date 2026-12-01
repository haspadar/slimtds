<?php

declare(strict_types=1);

use App\Admin\Repository\CampaignRepository;
use App\Admin\Repository\OfferRepository;
use App\Shared\CampaignIdGenerator;
use App\Shared\Db\Connection;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;

/**
 * A partner authenticates a postback with a token. Nothing the real application
 * keeps about the request may contain it, whichever way the partner sends it.
 */
beforeEach(function (): void {
    foreach (['core.postback_requests', 'core.conversions', 'stats.clicks', 'core.offers', 'core.campaigns'] as $table) {
        pdo()->exec("DELETE FROM {$table}");
    }
    $db = new Connection(pdo());
    $this->campaign = (new CampaignRepository($db, new CampaignIdGenerator()))->create(['name' => 'Secrets', 'slug' => 'sec01', 'is_active' => '1']);
    $this->offer = (new OfferRepository($db))->create(['name' => 'Secrets', 'url' => 'https://example.com/', 'is_active' => '1']);
    $this->click = (string) $db->fetchScalar(
        'INSERT INTO stats.clicks (id, campaign_id, offer_id, visitor_uuid, ip) VALUES (uuidv7(), :campaign, :offer, gen_random_uuid(), :ip) RETURNING id',
        ['campaign' => $this->campaign->id, 'offer' => $this->offer->id, 'ip' => '192.0.2.1'],
    );
    $this->app = (require dirname(__DIR__, 3) . '/config/app.php')();
});

function deliverPostback(object $test, string $uri, string $body = '', string $type = ''): int
{
    $request = (new ServerRequestFactory())->createServerRequest($body === '' ? 'GET' : 'POST', $uri, ['REMOTE_ADDR' => '192.0.2.9']);
    if ($body !== '') {
        $request = $request->withHeader('Content-Type', $type)->withBody((new StreamFactory())->createStream($body));
    }

    return $test->app->handle($request)->getStatusCode();
}

/** @return list<string> */
function storedPostbackQueries(): array
{
    return array_map('strval', pdo()->query('SELECT raw_query FROM core.conversions')->fetchAll(PDO::FETCH_COLUMN));
}

test('the real app keeps no journal of incoming postbacks', function (): void {
    deliverPostback($this, '/postback?subid=' . $this->click . '&token=' . $this->offer->postbackToken);

    expect((int) pdo()->query('SELECT count(*) FROM core.postback_requests')->fetchColumn())->toBe(0);
});

test('a conversion keeps the query without the token', function (): void {
    deliverPostback($this, '/postback?subid=' . $this->click . '&token=' . $this->offer->postbackToken . '&payout=1');

    expect(storedPostbackQueries())->toBe(['subid=' . $this->click . '&token=[hidden]&payout=1']);
});

test('a form body token is not stored', function (): void {
    $body = http_build_query(['subid' => $this->click, 'token' => $this->offer->postbackToken]);
    deliverPostback($this, '/postback', $body, 'application/x-www-form-urlencoded');

    expect(storedPostbackQueries())->toBe(['subid=' . $this->click . '&token=[hidden]']);
});

test('a JSON body token is not stored', function (): void {
    $body = json_encode(['subid' => $this->click, 'token' => $this->offer->postbackToken], JSON_THROW_ON_ERROR);
    deliverPostback($this, '/postback', $body, 'application/json');

    expect(storedPostbackQueries())->toBe(['subid=' . $this->click . '&token=[hidden]']);
});

test('an unattributed postback does not store the token', function (): void {
    deliverPostback($this, '/postback?subid=unresolved&token=' . $this->offer->postbackToken);

    expect(storedPostbackQueries())->toBe(['subid=unresolved&token=[hidden]']);
});

test('an anonymous campaign ping does not store the token', function (): void {
    deliverPostback($this, '/postback?token=' . $this->campaign->postbackToken);

    expect(storedPostbackQueries())->toBe(['token=[hidden]']);
});

test('a token under a percent-encoded name is not stored', function (): void {
    deliverPostback($this, '/postback?subid=' . $this->click . '&%74oken=' . $this->offer->postbackToken);

    expect(storedPostbackQueries())->toBe(['subid=' . $this->click . '&%74oken=[hidden]']);
});
