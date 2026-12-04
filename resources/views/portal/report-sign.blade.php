@extends('layouts.portal', ['title' => 'Procès-verbal de réception'])

@section('content')
    <div class="page-head">
        <div>
            <h1>Réception des travaux</h1>
            <p>{{ $report->title }} — à relire, puis à signer.</p>
        </div>
    </div>
    @include('reports._reception', ['action' => route('portal.report.sign', $report->public_token), 'pdfUrl' => route('portal.report.pdf', $report->public_token)])
@endsection
