<?php

namespace App\Service;

use App\Entity\AbstractDocument;
use App\Entity\Invoice;
use Dompdf\Dompdf;
use Dompdf\Options;
use Twig\Environment;

class PdfRenderer
{
    public function __construct(
        private Environment $twig,
        private CompanyProvider $companyProvider,
        private TotalsCalculator $totals,
        private string $projectDir,
    ) {
    }

    public function render(AbstractDocument $doc): string
    {
        $html = $this->twig->render($doc instanceof Invoice ? 'pdf/invoice.html.twig' : 'pdf/quote.html.twig', [
            'doc' => $doc,
            'company' => $this->companyProvider->get(),
            'totals' => $this->totals->compute($doc),
            'logo' => 'data:image/svg+xml;base64,'.base64_encode((string) file_get_contents($this->projectDir.'/public/img/logo.svg')),
        ]);

        $options = new Options();
        $options->setIsRemoteEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        $options->setChroot($this->projectDir.'/public');
        $pdf = new Dompdf($options);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();
        $font = $pdf->getFontMetrics()->getFont('DejaVu Sans');
        $pdf->getCanvas()->page_text(520, 812, 'Pagina {PAGE_NUM} di {PAGE_COUNT}', $font, 7, [0.45, 0.45, 0.45]);

        return (string) $pdf->output();
    }
}
