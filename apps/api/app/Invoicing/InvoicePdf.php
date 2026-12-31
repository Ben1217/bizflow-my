<?php

namespace App\Invoicing;

use App\Enums\DocumentType;
use App\Enums\IdType;
use App\Models\Note;
use App\Models\SalesDocument;
use App\MyInvois\ValidationLink;
use Dompdf\Canvas;
use Dompdf\Dompdf;
use Dompdf\FontMetrics;
use Dompdf\Options;
use Illuminate\Filesystem\LockableFile;
use Illuminate\Support\Facades\File;
use LogicException;
use RuntimeException;

/**
 * Prints an issued invoice, credit note or debit note. All of them are called invoice here. A note also shows the number
 * of its invoice and the reason. It only reads the invoice, its lines and its snapshots, and never the company, customer or
 * products as they are now. So the same invoice always gives the same pages, except that it gets the time it was sent once
 * LHDN accepts it and the QR code once LHDN finds it valid, and loses both and says so when it is cancelled.
 */
class InvoicePdf
{
    // Prints the characters that the first font does not have. It has no bold, so text of the user is never bold.
    private const CHINESE_FONT = 'Noto Sans SC';

    private const CHINESE_FONT_FILE = 'NotoSansSC-Regular.ttf';

    private const MAIN_FONT = 'DejaVu Sans';

    // The main font has these letters, but Dompdf neither joins them nor writes them from right to left.
    private const RIGHT_TO_LEFT = '/[\p{Arabic}\p{Hebrew}\p{Syriac}\p{Thaana}\p{Nko}]/u';

    // Dompdf leaves these out itself, for example the end of a line.
    private const CONTROL_CHARACTER = '/\p{Cc}/u';

    // In points, like everything below. The margins of the page are in the view.
    private const FOOTER_FONT_SIZE = 7.5;

    private const FOOTER_SIDE = 42.5;

    private const FOOTER_BOTTOM = 34;

    // The longest invoice that can be saved, with Chinese and Latin letters mixed, needs about 230 MB.
    private const MEMORY = '512M';

    private const GREY = [0.3, 0.3, 0.3];

    public function render(SalesDocument $invoice): string
    {
        // Read again, because the result of LHDN may be newer than this object.
        $note = $invoice instanceof Note ? $invoice : null;
        $invoice->refresh()->load(['lines', 'submissions']);
        $note?->load(['invoice', 'lines.originalLine']);
        $name = ucfirst($invoice->type->noun());
        $link = ValidationLink::of($invoice);
        $this->allowEnoughMemory();
        $pdf = $this->pdfWithFonts();
        $pdf->setPaper('A4');
        $pdf->loadHtml(view('pdf.invoice', [
            'invoice' => $invoice,
            'note' => $note,
            'name' => $name,
            'totalLabel' => match ($invoice->type) {
                DocumentType::Invoice => 'Total payable',
                DocumentType::CreditNote => 'Total credited',
                DocumentType::DebitNote => 'Total debited',
            },
            'seller' => $this->party($invoice->company_snapshot),
            'buyer' => $this->party($invoice->customer_snapshot),
            'acceptedSubmission' => $invoice->acceptedSubmission(),
            'validSubmission' => $invoice->validSubmission(),
            'qrCode' => $link === null ? null : QrCode::image($link),
        ])->render(), 'UTF-8');
        $pdf->render();
        $this->addFooter($pdf->getCanvas(), $pdf->getFontMetrics(), "{$name} {$invoice->number}");

        return $pdf->output();
    }

    /**
     * Finds the characters that would be missing or wrong on the invoice, each of them once.
     *
     * @return list<string>
     */
    public function unprintableCharacters(string $text): array
    {
        $characters = array_unique(mb_str_split($text));
        $this->allowEnoughMemory();
        $pdf = $this->pdfWithFonts();
        $canvas = $pdf->getCanvas();
        $fonts = array_map($pdf->getFontMetrics()->getFont(...), [self::MAIN_FONT, self::CHINESE_FONT]);

        return array_values(array_filter($characters, function (string $character) use ($canvas, $fonts): bool {
            if (preg_match(self::CONTROL_CHARACTER, $character) === 1) {
                return false;
            }

            return preg_match(self::RIGHT_TO_LEFT, $character) === 1
                || ! array_any($fonts, fn (?string $font): bool => $font !== null && $canvas->font_supports_char($font, $character));
        }));
    }

    /**
     * PHP allows 128 MB by default. A limit that is already higher, or no limit, stays as it is.
     */
    private function allowEnoughMemory(): void
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));

        if ($limit > 0 && $limit < ini_parse_quantity(self::MEMORY)) {
            ini_set('memory_limit', self::MEMORY);
        }
    }

    /**
     * Dompdf adds a font without a lock, so another request could read files that are only half written. Whoever comes
     * second waits here, and then finds the font already added.
     */
    private function pdfWithFonts(): Dompdf
    {
        $fontCache = $this->fontCache();
        $lock = (new LockableFile("{$fontCache}/lock", 'c'))->getExclusiveLock(block: true);

        try {
            // Created inside the lock too, because it reads the list of added fonts.
            $pdf = new Dompdf($this->options($fontCache));
            $this->addChineseFont($pdf->getFontMetrics());

            return $pdf;
        } finally {
            $lock->close();
        }
    }

    /**
     * The folder where Dompdf keeps what it worked out about each font, because reading a font takes long.
     */
    private function fontCache(): string
    {
        $folder = storage_path('framework/cache/pdf-fonts');

        // Not checked before, because another request could still create it in between. "Force" ignores that it exists.
        File::makeDirectory($folder, recursive: true, force: true);
        if (! File::isDirectory($folder)) {
            throw new RuntimeException("The folder {$folder} could not be created.");
        }

        return $folder;
    }

    private function options(string $fontCache): Options
    {
        return new Options([
            'fontDir' => $fontCache,
            'fontCache' => $fontCache,
            'defaultFont' => self::MAIN_FONT,
            // The view needs no other files, scripts or addresses, so nothing that a user typed can load one.
            'chroot' => [resource_path('fonts')],
            'isRemoteEnabled' => false,
            'isPhpEnabled' => false,
            'isJavascriptEnabled' => false,
        ]);
    }

    private function addChineseFont(FontMetrics $fonts): void
    {
        $isAdded = $fonts->registerFont(
            ['family' => self::CHINESE_FONT, 'weight' => 'normal', 'style' => 'normal'],
            'file://'.resource_path('fonts/'.self::CHINESE_FONT_FILE),
        );

        // Without it a Chinese name would be missing from the invoice, and nobody would notice.
        if (! $isAdded) {
            throw new RuntimeException('The font '.self::CHINESE_FONT_FILE.' could not be loaded.');
        }
    }

    /**
     * Added at the end, because the number of pages is not known before.
     */
    private function addFooter(Canvas $canvas, FontMetrics $fonts, string $title): void
    {
        $font = $fonts->getFont(self::MAIN_FONT) ?? throw new RuntimeException('The font '.self::MAIN_FONT.' could not be loaded.');
        $top = $canvas->get_height() - self::FOOTER_BOTTOM;

        $canvas->page_script(function (int $page, int $count, Canvas $canvas) use ($fonts, $font, $top, $title): void {
            $pages = "Page {$page} of {$count}";
            $left = $canvas->get_width() - self::FOOTER_SIDE - $fonts->getTextWidth($pages, $font, self::FOOTER_FONT_SIZE);

            $canvas->text(self::FOOTER_SIDE, $top, $title, $font, self::FOOTER_FONT_SIZE, self::GREY);
            $canvas->text($left, $top, $pages, $font, self::FOOTER_FONT_SIZE, self::GREY);
        });
    }

    /**
     * The same details as on the page of the invoice. The ID number of a person is left out on purpose.
     *
     * @param  array<string, mixed>|null  $snapshot
     * @return array{name: string, address: list<string>, details: array<string, string>}
     */
    public function party(?array $snapshot): array
    {
        if ($snapshot === null) {
            throw new LogicException('Only an issued invoice has the details that its PDF needs.');
        }

        return [
            'name' => $snapshot['name'],
            'address' => array_values(array_filter([
                $snapshot['address_line_1'],
                $snapshot['address_line_2'],
                $snapshot['address_line_3'],
                implode(' ', array_filter([$snapshot['postcode'], $snapshot['city']])),
                implode(', ', array_filter([$snapshot['state'], $snapshot['country_code']])),
            ])),
            'details' => array_filter([
                'TIN' => $snapshot['tin'],
                'Registration number' => IdType::ofSeller($snapshot)->isPersonal() ? null : ($snapshot['registration_number'] ?? null),
                'SST number' => $snapshot['sst_number'],
                'Phone' => $snapshot['phone'],
                'Email' => $snapshot['email'],
            ]),
        ];
    }
}
