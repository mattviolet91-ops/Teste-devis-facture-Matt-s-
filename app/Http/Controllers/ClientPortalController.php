<?php

namespace App\Http\Controllers;

use App\Http\Requests\UrgentConfirmationRequest;
use App\Models\Invoice;
use App\Models\OnlinePayment;
use App\Models\Quote;
use App\Models\Report;
use App\Services\ClientLinkService;
use App\Services\DocumentCalculator;
use App\Services\MyposGateway;
use App\Services\PdfService;
use App\Services\ProposalService;
use App\Services\ReportService;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Espace client, sans compte : accessible uniquement avec le lien secret
 * envoyé par email. Consultation, PDF, acceptation signée, refus ou demande
 * de modification.
 */
class ClientPortalController extends Controller
{
    public function __construct(
        private readonly ClientLinkService $links,
        private readonly PdfService $pdf,
        private readonly DocumentCalculator $calculator,
    ) {}

    public function quote(string $token): View
    {
        $quote = $this->findQuote($token);
        if (! auth()->check()) {
            $this->links->markViewed($quote);
        }

        // Plusieurs propositions pour le même travail : celles que le client a reçues.
        $proposals = $quote->proposals()->filter(fn (Quote $q) => $q->number !== null && $q->public_token !== null)->values();
        // Le client avait accepté une autre proposition et celle-ci lui est reproposée.
        $previous = in_array($quote->status, ProposalService::OPEN, true) ? ProposalService::chosen($quote) : null;

        return view('portal.quote', [
            'quote' => $quote->load(['client', 'worksite', 'lines', 'replacedBy']),
            'totals' => $this->totals($quote),
            'proposals' => $proposals->count() > 1 ? $proposals : collect(),
            'letters' => ProposalService::letters($proposals),
            'previous' => $previous,
            'switchProblem' => $previous ? app(ProposalService::class)->switchProblem($previous) : null,
        ]);
    }

    public function quotePdf(string $token): Response
    {
        $quote = $this->findQuote($token);

        return $this->pdfResponse($quote);
    }

    public function sign(Request $request, string $token): RedirectResponse
    {
        $quote = $this->findQuote($token);
        abort_unless($quote->canBeSignedOnline(), 409, 'Ce devis ne peut plus être accepté en ligne.');
        $previous = ProposalService::chosen($quote);
        abort_if($previous && app(ProposalService::class)->switchProblem($previous), 409, 'Cette proposition ne peut pas être acceptée en ligne pour le moment : contactez-nous.');

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:160'],
            'signature' => ['required', 'string', 'max:800000'],
            'agree' => ['accepted'],
        ], [
            'name.required' => 'Indiquez votre nom et prénom.',
            'signature.required' => 'Signez dans le cadre avec le doigt ou la souris.',
            'agree.accepted' => 'Cochez la case « Bon pour accord » pour accepter le devis.',
        ]);

        try {
            $this->links->sign($quote, trim($data['name']), $data['signature'], $request->ip(), $request->userAgent());
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['signature' => 'La signature n\'a pas pu être lue. Effacez et signez de nouveau.']);
        }

        return redirect()->route('portal.quote', $token)->with('status', 'Merci ! Votre accord a bien été enregistré.');
    }

    /** Lien envoyé par l'artisan : le client confirme avoir demandé une intervention urgente. */
    public function urgent(string $token): View|RedirectResponse
    {
        $quote = $this->findQuote($token);
        if (! $quote->canConfirmUrgent()) {
            return redirect()->route('portal.quote', $token);
        }

        return view('quotes.urgent', [
            'quote' => $quote->load('client'),
            'action' => route('portal.quote.urgent.confirm', $token),
            'back' => route('portal.quote', $token),
        ]);
    }

    public function confirmUrgent(UrgentConfirmationRequest $request, string $token): RedirectResponse
    {
        $quote = $this->findQuote($token);
        abort_unless($quote->canConfirmUrgent(), 409, 'Cette confirmation n\'est plus possible.');
        $data = $request->validated();

        try {
            $this->links->confirmUrgent($quote, trim($data['name']), trim($data['reason']), $data['signature'], $request->ip(), onSite: false);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['signature' => 'La signature n\'a pas pu être lue. Effacez et signez de nouveau.']);
        }

        return redirect()->route('portal.quote', $token)->with('status', 'Merci ! Votre demande d\'intervention urgente est confirmée.');
    }

    public function refuse(Request $request, string $token): RedirectResponse
    {
        $quote = $this->findQuote($token);
        abort_unless($quote->canBeSignedOnline(), 409);
        $data = $request->validate(['comment' => ['nullable', 'string', 'max:2000']]);

        $this->links->refuse($quote, $data['comment'] ?? null);

        return redirect()->route('portal.quote', $token)->with('status', 'Votre réponse a bien été transmise. Merci de nous avoir répondu.');
    }

    /** Le client garde la proposition qu'il avait acceptée (celle-ci lui avait été reproposée). */
    public function keep(string $token): RedirectResponse
    {
        $quote = $this->findQuote($token);
        $previous = ProposalService::chosen($quote);
        abort_unless($previous && in_array($quote->status, ProposalService::OPEN, true), 409);
        $this->links->keepChosen($quote, $previous);

        return redirect()->route('portal.quote', $previous->public_token)->with('status', 'C\'est noté : vous gardez cette proposition. Merci !');
    }

    public function requestChange(Request $request, string $token): RedirectResponse
    {
        $quote = $this->findQuote($token);
        abort_unless(in_array($quote->status, ['sent', 'expired'], true), 409);
        $data = $request->validate(['comment' => ['required', 'string', 'min:3', 'max:2000']], [
            'comment.required' => 'Décrivez la modification souhaitée.',
        ]);

        $this->links->requestChange($quote, $data['comment']);

        return redirect()->route('portal.quote', $token)->with('status', 'Votre demande a bien été transmise. Nous revenons vers vous rapidement avec un devis modifié.');
    }

    public function invoice(string $token): View
    {
        $invoice = Invoice::query()->where('public_token', $token)->whereNotNull('number')->firstOrFail();
        if (! auth()->check()) {
            $this->links->markViewed($invoice);
        }

        return view('portal.invoice', [
            'invoice' => $invoice->load(['client', 'worksite', 'lines', 'quote']),
            'totals' => $this->totals($invoice),
        ]);
    }

    /** Paiement par carte : formulaire signé envoyé automatiquement à myPOS. */
    public function pay(Request $request, string $token, MyposGateway $mypos): View|RedirectResponse
    {
        $invoice = Invoice::query()->where('public_token', $token)->whereNotNull('number')->firstOrFail();
        if (! $mypos->visibleTo($request) || ! $invoice->acceptsPayments() || $invoice->balance() <= 0) {
            return redirect()->route('portal.invoice', $token);
        }
        if ($from = $invoice->paymentWaitUntil()) {
            return redirect()->route('portal.invoice', $token)->with('status', 'Le paiement de cette facture sera possible à partir du '.$from->format('d/m/Y').' (délai légal de 7 jours après la signature du devis).');
        }

        // Paiement d'une partie : montant choisi par le client (au moins 1 €, au plus le reste à payer).
        $amount = $invoice->balance();
        if ($request->filled('montant')) {
            $chosen = Money::parse((string) $request->query('montant'));
            if (! $chosen || $chosen > $invoice->balance() || ($chosen < $invoice->balance() && $chosen < MyposGateway::MIN_PARTIAL)) {
                return redirect()->route('portal.invoice', array_filter(['token' => $token, 'essai' => $request->boolean('essai') ? 1 : null]))
                    ->withErrors(['montant' => 'Indiquez un montant entre '.Money::format(MyposGateway::MIN_PARTIAL).' et '.Money::format($invoice->balance()).'.'])->withInput();
            }
            $amount = $chosen;
        }

        $attempt = $mypos->start($invoice, $amount);
        $form = $mypos->purchaseForm(
            $attempt,
            route('portal.invoice.paid', $token),
            route('portal.invoice.pay-cancel', $token),
            route('portal.mypos.notify'),
        );

        return view('portal.pay', ['invoice' => $invoice, 'amount' => $attempt->amount, 'form' => $form, 'test' => $attempt->test]);
    }

    /** Retour du client après paiement (la confirmation fiable arrive par la notification myPOS). */
    public function paid(string $token): RedirectResponse
    {
        return redirect()->route('portal.invoice', $token)->with('status', 'Merci ! Votre paiement a bien été transmis. La facture sera marquée réglée dès sa confirmation.');
    }

    public function payCancelled(Request $request, string $token): RedirectResponse
    {
        if ($order = $request->input('OrderID')) {
            // Seulement une tentative de la facture de ce lien.
            OnlinePayment::query()->where('order_id', (string) $order)->where('status', 'pending')
                ->whereHas('invoice', fn ($q) => $q->where('public_token', $token))->update(['status' => 'cancelled']);
        }

        return redirect()->route('portal.invoice', $token)->with('status', 'Paiement annulé : aucun montant n\'a été débité.');
    }

    public function invoicePdf(string $token): Response
    {
        $invoice = Invoice::query()->where('public_token', $token)->whereNotNull('number')->firstOrFail();

        return $this->pdfResponse($invoice);
    }

    /** Rapport d'intervention : le PDF, directement. */
    /** Lien d'un rapport : le PDF ; un procès-verbal pas encore signé s'ouvre sur sa page de signature. */
    public function report(string $token): Response|View
    {
        $report = Report::query()->where('public_token', $token)->whereHas('client')->firstOrFail();
        if ($report->kind() === 'reception' && ! $report->isSigned()) {
            return view('portal.report-sign', ['report' => $report->load(['client', 'worksite'])]);
        }

        return $this->reportPdf($token);
    }

    public function reportPdf(string $token): Response
    {
        $report = Report::query()->where('public_token', $token)->whereHas('client')->firstOrFail();
        $pdf = app(PdfService::class);

        return response($pdf->renderReport($report), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$pdf->reportFilename($report).'"',
            'X-Robots-Tag' => 'noindex',
        ]);
    }

    /** Le client signe en ligne le procès-verbal de réception. */
    public function signReport(Request $request, string $token): RedirectResponse
    {
        $report = Report::query()->where('public_token', $token)->whereHas('client')->firstOrFail();
        abort_unless($report->kind() === 'reception' && ! $report->isSigned(), 409, 'Ce procès-verbal est déjà signé.');
        $data = ReportController::signatureData($request);
        try {
            app(ReportService::class)->sign($report, trim($data['name']), $data['signature'], $request->ip(), onSite: false);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['signature' => 'La signature n\'a pas pu être lue. Effacez et signez de nouveau.']);
        }

        return redirect()->route('portal.report', $token)->with('status', 'Merci ! Le procès-verbal est signé.');
    }

    /** Seul un devis envoyé (numéroté) est visible par le client. */
    private function findQuote(string $token): Quote
    {
        return Quote::query()->where('public_token', $token)->whereNotNull('number')->firstOrFail();
    }

    private function totals(Quote|Invoice $document): array
    {
        return $this->calculator->calculate(
            $document->lines()->get()->map->toCalculation()->values()->all(),
            $document->discount_type,
            (int) $document->discount_value,
            $document->isFranchise(),
        );
    }

    private function pdfResponse(Quote|Invoice $document): Response
    {
        return response($this->pdf->content($document), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$this->pdf->filename($document).'"',
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
