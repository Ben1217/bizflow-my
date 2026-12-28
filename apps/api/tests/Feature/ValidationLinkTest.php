<?php

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Invoicing\QrCode;
use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\Models\SalesDocument;
use App\Models\User;
use App\MyInvois\ValidationLink;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

const LINK = 'https://portal.myinvois.test/DOCUMENT1/share/LONG1';

beforeEach(function () {
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    $this->user = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $this->user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->link = fn (SalesDocument $invoice): ?string => currentCompany()->runFor(
        $this->company, fn (): ?string => ValidationLink::of($invoice->fresh() ?? $invoice),
    );
    $this->url = fn (SalesDocument $invoice): string => "/api/companies/{$invoice->company_id}/invoices/{$invoice->id}";
});

test('a valid invoice has the link that LHDN describes', function () {
    expect(($this->link)(validIn($this->company)))->toBe(LINK);
});

test('uses the portal of each environment, also with a slash at the end', function (string $portal) {
    config(['myinvois.portal_url' => "{$portal}/", 'myinvois.allow_production' => true]);

    expect(($this->link)(validIn($this->company)))->toBe("{$portal}/DOCUMENT1/share/LONG1");
})->with(['http://localhost:8090', 'https://preprod.myinvois.hasil.gov.my', 'https://myinvois.hasil.gov.my']);

test('the IDs cannot change where the link goes', function () {
    $invoice = validIn($this->company, ['document_uuid' => '../a?b#c', 'long_id' => 'x/y z&"<']);

    expect(($this->link)($invoice))->toBe('https://portal.myinvois.test/..%2Fa%3Fb%23c/share/x%2Fy%20z%26%22%3C');
});

test('only a valid invoice has a link, even when both IDs are there', function (string $status) {
    $invoice = validIn($this->company);
    currentCompany()->runFor($this->company, fn () => $invoice->forceFill(['status' => $status])->save());

    expect(($this->link)($invoice))->toBeNull();
    $this->getJson(($this->url)($invoice))->assertOk()->assertJsonPath('data.lhdn.validation_link', null);
})->with(['queued', 'needs_reconciliation', 'submitted', 'invalid', 'rejected']);

test('there is no link without both IDs', function (array $submission) {
    $invoice = validIn($this->company, $submission);

    expect(($this->link)($invoice))->toBeNull();
    $this->getJson(($this->url)($invoice))->assertOk()->assertJsonPath('data.lhdn.validation_link', null);
})->with([
    'no long ID' => [['long_id' => null]],
    'empty long ID' => [['long_id' => '']],
    'empty document ID' => [['document_uuid' => '']],
    'not accepted, so no document ID' => [['status' => 'rejected', 'document_uuid' => null]],
]);

test('a draft and an invoice that was never sent have no link', function () {
    expect(($this->link)(draftIn($this->company)))->toBeNull()
        ->and(($this->link)(issuedIn($this->company)))->toBeNull();
});

test('a wrong setting is a clear mistake, and not an invoice without its QR code', function (?string $portal, string $message) {
    app()->detectEnvironment(fn (): string => 'production');
    config(['myinvois.portal_url' => $portal]);

    expect(fn () => ($this->link)(validIn($this->company)))->toThrow(LogicException::class, $message);
})->with([
    'missing' => [null, 'MYINVOIS_PORTAL_URL is not set.'],
    'not safe' => ['http://myinvois.hasil.gov.my', 'MYINVOIS_PORTAL_URL must start with https'],
]);

test('a member of the company gets the link, also after the connection is gone', function () {
    $invoice = validIn($this->company);
    $this->getJson(($this->url)($invoice))->assertOk()->assertJsonPath('data.lhdn.validation_link', LINK);

    currentCompany()->runFor($this->company, fn () => MyInvoisConnection::query()->delete());

    $this->getJson(($this->url)($invoice))->assertOk()->assertJsonPath('data.lhdn.validation_link', LINK);
});

test('T-24: nobody else gets the link', function () {
    $foreign = validIn(Company::factory()->create(COMPANY_DETAILS));
    foreach ([($this->url)($foreign), "/api/companies/{$this->company->id}/invoices/{$foreign->id}"] as $url) {
        expect($this->getJson($url)->assertNotFound()->getContent())->not->toContain('LONG1');
    }

    // Without a login.
    config(['auth.guards.web.driver' => 'session']);
    auth()->forgetGuards();
    $own = validIn($this->company, ['document_uuid' => 'DOCUMENT2', 'long_id' => 'LONG2']);
    foreach ([($this->url)($own), ($this->url)($own).'/pdf'] as $url) {
        expect($this->getJson($url)->assertUnauthorized()->getContent())->not->toContain('LONG2');
    }
});

test('the link and the long ID are not in the list of invoices, and never logged', function () {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.json_encode($event->context).($event->context['exception'] ?? '');
    });
    $invoice = validIn($this->company);

    expect($this->getJson("/api/companies/{$this->company->id}/invoices")->assertOk()->getContent())->not->toContain('LONG1');
    $this->get(($this->url)($invoice).'/pdf')->assertOk();
    config(['myinvois.portal_url' => null]);
    $this->getJson(($this->url)($invoice))->assertServerError()->assertDontSee('LONG1');
    $this->get(($this->url)($invoice).'/pdf')->assertServerError()->assertDontSee('LONG1');

    expect($logged)->toHaveCount(2)->and(implode('', $logged))->toContain('MYINVOIS_PORTAL_URL')->not->toContain('LONG1')->not->toContain('/share/');
});

/**
 * Which squares of a drawn QR code are dark, by looking at the middle of each of them.
 *
 * @return list<list<int>>
 */
function squaresOf(string $svg): array
{
    preg_match('/viewBox="0 0 (\d+) \d+"/', $svg, $box);
    preg_match('/<path[^>]* d="([^"]+)"/', $svg, $path);
    // Every outline as a list of corners. The code only has straight lines.
    $outlines = array_map(function (string $outline): array {
        preg_match_all('/(-?[\d.]+) (-?[\d.]+)/', $outline, $corners, PREG_SET_ORDER);

        return array_map(fn (array $corner): array => [(float) $corner[1], (float) $corner[2]], $corners);
    }, array_filter(explode('Z', $path[1])));
    preg_match('/<g transform="scale\(([\d.]+)\)"/', $svg, $scale);
    preg_match('/translate\((\d+),(\d+)\)/', $svg, $shift);
    $size = (int) round((int) $box[1] / (float) $scale[1]);

    $isDark = function (float $x, float $y) use ($outlines): int {
        $crossings = 0;
        foreach ($outlines as $corners) {
            foreach ($corners as $index => [$x1, $y1]) {
                [$x2, $y2] = $corners[($index + 1) % count($corners)];
                $crossings += ($y1 > $y) !== ($y2 > $y) && $x1 > $x ? 1 : 0;
            }
        }

        return $crossings % 2;
    };

    return array_map(
        fn (int $y): array => array_map(fn (int $x): int => $isDark($x + 0.5 - (int) $shift[1], $y + 0.5 - (int) $shift[2]), range(0, $size - 1)),
        range(0, $size - 1),
    );
}

test('the QR code draws exactly the squares of the link, with a white border of four', function (string $link) {
    $svg = (string) base64_decode(Str::after(QrCode::image($link), 'data:image/svg+xml;base64,'), strict: true);
    $matrix = Encoder::encode($link, ErrorCorrectionLevel::M())->getMatrix();
    $width = $matrix->getWidth();

    $drawn = squaresOf($svg);

    expect($drawn)->toHaveCount($width + 8);
    foreach ($drawn as $y => $row) {
        foreach ($row as $x => $square) {
            $isInside = $x >= 4 && $y >= 4 && $x < $width + 4 && $y < $width + 4;
            if ($square !== ($isInside ? $matrix->get($x - 4, $y - 4) : 0)) {
                $this->fail("The square {$x}, {$y} is wrong.");
            }
        }
    }
})->with([
    'short' => [LINK],
    'the longest' => ['https://preprod.myinvois.hasil.gov.my/'.str_repeat('D', 100).'/share/'.str_repeat('L', 255)],
]);
