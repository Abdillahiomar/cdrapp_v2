<?php

use Livewire\Volt\Component;
use App\Models\Transaction;
use App\Models\ExportRequest;
use App\Jobs\GenerateTransactionsExport;
use Livewire\WithPagination;

new class extends Component {

    use WithPagination;

    public $ORDERID        = '';
    public array $TRANS_STATUS = [];
    public $CHANNEL        = '';
    public $INITATE_DATE   = '';
    public $REASON_TYPE    = '';
    public array $REASON_NAMES = [];
    public array $TXN_INDEXES  = [];
    public $DEBIT_MSISDN   = '';
    public $DEBIT_PROFILE  = '';
    public $CREDIT_MSISDN  = '';
    public $CREDIT_PROFILE = '';
    public $ACTUAL_AMOUNT  = '';
    public $FEE            = '';
    public $COMMISSION     = '';
    public $AVAILABLE_BALANCE = '';

    public string $DEBIT_SEGMENT  = '';
    public string $CREDIT_SEGMENT = '';

    public $date_debut = '';
    public $date_fin   = '';

    public $searched = false;


    public function search()
    {
        $this->resetPage();
        $this->searched = true;
    }

    public function resetFilters()
    {
        $this->TRANS_STATUS   = [];
        $this->CHANNEL        = '';
        $this->ORDERID        = '';
        $this->DEBIT_MSISDN   = '';
        $this->CREDIT_MSISDN  = '';
        $this->REASON_TYPE    = '';
        $this->TXN_INDEXES    = [];
        $this->date_debut     = '';
        $this->date_fin       = '';
        $this->searched       = false;
        $this->REASON_NAMES   = [];
        $this->DEBIT_SEGMENT  = '';
        $this->CREDIT_SEGMENT = '';
        $this->resetPage();
    }

    /** Types modifiés : on ne garde que les reasons des types encore cochés */
    public function updated($property): void
    {
        if (str_starts_with($property, 'TXN_INDEXES')) {
            $allowed = $this->getreasonTypes()->pluck('reason_index')->map(fn ($v) => (string) $v)->all();
            $this->REASON_NAMES = array_values(array_intersect(array_map('strval', $this->REASON_NAMES), $allowed));
            $this->resetPage();
        }
    }

    public function getreasonTypes()
    {
        if (empty($this->TXN_INDEXES)) return collect();

        return \App\Models\ReasonType::whereIn('txn_index', $this->TXN_INDEXES)
            ->orderBy('reason_name')
            ->get();
    }

    /**
     * Applique tous les filtres actifs à une requête Transaction.
     * Délègue à App\Support\TransactionFilters, partagée avec le job d'export
     * en arrière-plan pour garantir un résultat identique.
     */
    private function applyFilters($query)
    {
        return \App\Support\TransactionFilters::apply($query, $this->currentFilters());
    }

    /**
     * Snapshot des filtres actifs, sérialisable (utilisé pour l'export en file d'attente).
     */
    private function currentFilters(): array
    {
        return [
            'ORDERID'       => $this->ORDERID,
            'DEBIT_MSISDN'  => $this->DEBIT_MSISDN,
            'CREDIT_MSISDN' => $this->CREDIT_MSISDN,
            'TXN_INDEXES'   => $this->TXN_INDEXES,
            'REASON_NAMES'  => $this->REASON_NAMES,
            'TRANS_STATUS'  => $this->TRANS_STATUS,
            'CHANNEL'       => $this->CHANNEL,
            'date_debut'    => $this->date_debut,
            'date_fin'      => $this->date_fin,
            'DEBIT_SEGMENT' => $this->DEBIT_SEGMENT,
            'CREDIT_SEGMENT'=> $this->CREDIT_SEGMENT,
        ];
    }

    public function with()
    {
        $transaction_types = \App\Models\TransactionType::all();
        $segments          = \App\Models\Segment::all();

        // Les exports déjà téléchargés (uploaded) ou en échec ne sont pas affichés
        $myExports = ExportRequest::where('user_id', auth()->id())
            ->where('source', 'transactions')
            ->whereIn('status', ['pending', 'processing', 'done'])
            ->latest()
            ->limit(5)
            ->get();

        if (!$this->searched) {
            return [
                'transactions'      => null,
                'transaction_types' => $transaction_types,
                'segments'          => $segments,
                'reason_types'      => $this->getreasonTypes(),
                'myExports'         => $myExports,
            ];
        }

        $query = $this->applyFilters(Transaction::query());

        return [
            // Eager loading de transactionType ET reasonType pour éviter le N+1
            'transactions'      => $query
                                        ->with(['transactionType', 'reasonType'])
                                        ->orderBy('transaction_initiated_time', 'desc')
                                        ->paginate(100),
            'transaction_types' => $transaction_types,
            'segments'          => $segments,
            'reason_types'      => $this->getreasonTypes(),
            'myExports'         => $myExports,
        ];
    }

    public function exportExcel()
    {
        $this->queueExport('excel');
    }

    public function exportCsv()
    {
        $this->queueExport('csv');
    }

    /**
     * Crée une demande d'export et la place en file d'attente : la génération
     * du fichier (potentiellement longue) tourne en arrière-plan via un worker
     * de queue, au lieu de bloquer un worker PHP pendant la requête HTTP.
     */
    private function queueExport(string $type): void
    {
        $exportRequest = ExportRequest::create([
            'user_id' => auth()->id(),
            'type'    => $type,
            'status'  => 'pending',
            'filters' => $this->currentFilters(),
        ]);

        GenerateTransactionsExport::dispatch($exportRequest);

        session()->flash('export-message', "Export {$type} lancé — vous pourrez le télécharger ci-dessous une fois prêt.");
    }

    public function downloadExport(int $exportId)
    {
        $export = ExportRequest::where('user_id', auth()->id())->findOrFail($exportId);

        if (!in_array($export->status, ['done', 'uploaded']) || !$export->file_path || !\Storage::disk('local')->exists($export->file_path)) {
            session()->flash('export-error', "Ce fichier n'est plus disponible.");
            return null;
        }

        if ($export->status === 'done') {
            $export->update(['status' => 'uploaded', 'downloaded_at' => now()]);
        }

        return response()->download(
            \Storage::disk('local')->path($export->file_path),
            $export->fileName()
        );
    }

}; ?>

<div>
<div style="padding:24px;">

    {{-- FILTRES --}}
    <div style="background:#fff; border:1px solid #e5e7eb; border-radius:10px; padding:20px; margin-bottom:20px;">

        <p style="font-size:13px; font-weight:600; color:#111827; margin-bottom:14px;">
            Transactions : Filtres de recherche
        </p>

        <div style="display:grid; grid-template-columns:repeat(3, 1fr); gap:12px; margin-bottom:12px;">

            <div>
                <label style="font-size:11px; color:#6b7280; display:block; margin-bottom:4px;">Date début</label>
                <input type="date"
                       wire:model="date_debut"
                       style="width:100%; border:1px solid #d1d5db; border-radius:7px; padding:8px 10px; font-size:13px; color:#111827; outline:none;">
            </div>

            <div>
                <label style="font-size:11px; color:#6b7280; display:block; margin-bottom:4px;">Date fin</label>
                <input type="date"
                       wire:model="date_fin"
                       style="width:100%; border:1px solid #d1d5db; border-radius:7px; padding:8px 10px; font-size:13px; color:#111827; outline:none;">
            </div>

            {{-- Transaction Type : appliqué tout de suite, pour charger les reasons correspondantes --}}
            <div>
                <label style="font-size:11px; color:#6b7280; display:block; margin-bottom:4px;">Transaction Type</label>
                <x-multi-select model="TXN_INDEXES" :options="$transaction_types->sortBy('txn_type_name')->pluck('txn_type_name', 'txn_index')"
                                all="Tous les types" noun="types sélectionnés" />
            </div>

            {{-- Reason Type : dépend des types cochés --}}
            <div>
                <label style="font-size:11px; color:#6b7280; display:block; margin-bottom:4px;">Reason Type</label>
                <x-multi-select model="REASON_NAMES" :options="$reason_types->pluck('reason_name', 'reason_index')"
                                :all="$TXN_INDEXES ? 'Toutes les reasons' : 'Choisir un type d\'abord'" noun="reasons sélectionnées"
                                :live="false" :disabled="!$TXN_INDEXES" />
            </div>

            <div>
                <label style="font-size:11px; color:#6b7280; display:block; margin-bottom:4px;">Debit Party (MSISDN)</label>
                <input type="text"
                       wire:model="DEBIT_MSISDN"
                       placeholder="Ex: 25377000000"
                       style="width:100%; border:1px solid #d1d5db; border-radius:7px; padding:8px 10px; font-size:13px; color:#111827; outline:none;">
            </div>

            <div>
                <label style="font-size:11px; color:#6b7280; display:block; margin-bottom:4px;">Debit Segment</label>
                <select wire:model="DEBIT_SEGMENT"
                        style="width:100%; border:1px solid #d1d5db; border-radius:7px; padding:8px 10px; font-size:13px; color:#111827; outline:none; background:#fff;">
                    <option value="">Tous les segments</option>
                    @foreach($segments as $segment)
                        <option value="{{ $segment->SEGMENT_ID }}">{{ $segment->SEGMENT_NAME }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label style="font-size:11px; color:#6b7280; display:block; margin-bottom:4px;">Credit Party (MSISDN)</label>
                <input type="text"
                       wire:model="CREDIT_MSISDN"
                       placeholder="Ex: 25377000000"
                       style="width:100%; border:1px solid #d1d5db; border-radius:7px; padding:8px 10px; font-size:13px; color:#111827; outline:none;">
            </div>

            <div>
                <label style="font-size:11px; color:#6b7280; display:block; margin-bottom:4px;">Credit Segment</label>
                <select wire:model="CREDIT_SEGMENT"
                        style="width:100%; border:1px solid #d1d5db; border-radius:7px; padding:8px 10px; font-size:13px; color:#111827; outline:none; background:#fff;">
                    <option value="">Tous les segments</option>
                    @foreach($segments as $segment)
                        <option value="{{ $segment->SEGMENT_ID }}">{{ $segment->SEGMENT_NAME }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label style="font-size:11px; color:#6b7280; display:block; margin-bottom:4px;">Transaction ID</label>
                <input type="text"
                    wire:model="ORDERID"
                    placeholder="Ex: 000123456789"
                    style="width:100%; border:1px solid #d1d5db; border-radius:7px; padding:8px 10px; font-size:13px; color:#111827; outline:none;">
            </div>

            <div>
                <label style="font-size:11px; color:#6b7280; display:block; margin-bottom:4px;">Canal</label>
                <select wire:model="CHANNEL"
                        style="width:100%; border:1px solid #d1d5db; border-radius:7px; padding:8px 10px; font-size:13px; color:#111827; outline:none; background:#fff;">
                    <option value="">Tous les canaux</option>
                    <option value="APP">MOBILE APP</option>
                    <option value="USSD">USSD</option>
                    <option value="API">API</option>
                    <option value="SYSTEM">SYSTEM</option>
                </select>
            </div>

            <div>
                <label style="font-size:11px; color:#6b7280; display:block; margin-bottom:4px;">Statut</label>
                <x-multi-select model="TRANS_STATUS"
                                :options="['Completed' => 'Completed', 'Cancelled' => 'Cancelled', 'Authorized' => 'Pending', 'Declined' => 'Declined']"
                                all="Tous les statuts" noun="statuts sélectionnés" :live="false" />
            </div>

        </div>

        {{-- Boutons --}}
        <div style="display:flex; align-items:center; gap:10px; margin-top:4px;">
            <button wire:click="search"
                    wire:loading.attr="disabled"
                    wire:target="search"
                    style="background:#00843D; color:#fff; font-size:13px; font-weight:600; padding:9px 22px; border-radius:8px; border:none; cursor:pointer; display:flex; align-items:center; gap:7px;">

                <span wire:loading.remove wire:target="search" style="display:flex; align-items:center; gap:7px;">
                    <svg width="14" height="14" viewBox="0 0 16 16" fill="white">
                        <circle cx="6.5" cy="6.5" r="4.5" stroke="white" stroke-width="1.5" fill="none"/>
                        <path d="M10.5 10.5L14 14" stroke="white" stroke-width="1.5" stroke-linecap="round"/>
                    </svg>
                    Rechercher
                </span>

                <span wire:loading.inline-flex wire:target="search" style="align-items:center; gap:7px;">
                    <svg width="14" height="14" viewBox="0 0 40 40" fill="none" style="animation:spin 0.8s linear infinite;">
                        <circle cx="20" cy="20" r="16" stroke="rgba(255,255,255,0.3)" stroke-width="4"/>
                        <path d="M20 4a16 16 0 0116 16" stroke="white" stroke-width="4" stroke-linecap="round"/>
                    </svg>
                    Chargement...
                </span>
            </button>

            <style>
            @keyframes spin {
                from { transform: rotate(0deg); }
                to   { transform: rotate(360deg); }
            }
            </style>

            @if($searched)
                <button wire:click="resetFilters"
                        style="background:#f3f4f6; color:#374151; font-size:13px; font-weight:500; padding:9px 18px; border-radius:8px; border:1px solid #e5e7eb; cursor:pointer;">
                    Réinitialiser
                </button>
            @endif

            @if($searched && $transactions->total() > 0)
                <button onclick="lancerExport({{ $transactions->total() }})"
                        style="background:#fff; color:#1B2F6E; font-size:13px; font-weight:600; padding:9px 18px; border-radius:8px; border:1.5px solid #1B2F6E; cursor:pointer; display:flex; align-items:center; gap:7px;">
                    <svg width="14" height="14" viewBox="0 0 16 16" fill="#1B2F6E">
                        <path d="M2 3h9l3 3v8a1 1 0 01-1 1H2a1 1 0 01-1-1V4a1 1 0 011-1z"/>
                        <path d="M9 3v4h4" stroke="#1B2F6E" stroke-width="1" fill="none"/>
                        <path d="M8 8v5M5 11l3 2 3-2" stroke="#1B2F6E" stroke-width="1.2" fill="none" stroke-linecap="round"/>
                    </svg>
                    Exporter
                </button>
            @endif
        </div>
    </div>

    {{-- FLASH EXPORT --}}
    @if(session('export-message'))
        <div style="background:#E5F5ED; color:#005C2B; border:1px solid #a7d7b8; border-radius:8px; padding:12px 16px; margin-bottom:16px; font-size:13px;">
            {{ session('export-message') }}
        </div>
    @endif
    @if(session('export-error'))
        <div style="background:#FDE8E8; color:#7F1D1D; border:1px solid #f3b4b4; border-radius:8px; padding:12px 16px; margin-bottom:16px; font-size:13px;">
            {{ session('export-error') }}
        </div>
    @endif

    {{-- MES EXPORTS --}}
    @if($myExports->isNotEmpty())
        <div style="background:#fff; border:1px solid #e5e7eb; border-radius:10px; padding:16px; margin-bottom:16px;"
             @if($myExports->whereIn('status', ['pending', 'processing'])->isNotEmpty()) wire:poll.5s @endif>
            <p style="font-size:12px; font-weight:600; color:#111827; margin:0 0 10px;">Mes exports récents</p>
            <div style="display:flex; flex-direction:column; gap:6px;">
                @foreach($myExports as $export)
                    <div style="display:flex; align-items:center; justify-content:space-between; padding:8px 12px; background:#F7F8FC; border-radius:7px; font-size:12px;">
                        <div style="display:flex; align-items:center; gap:10px;">
                            <span style="color:#111827; font-weight:500;">{{ strtoupper($export->type) }}</span>
                            <span style="color:#9ca3af;">{{ $export->created_at->format('d/m/Y H:i') }}</span>
                            @if($export->status === 'pending')
                                <span style="background:#FEF3C7; color:#92400E; font-size:10px; font-weight:600; padding:2px 8px; border-radius:20px;">En attente</span>
                            @elseif($export->status === 'processing')
                                <span style="background:#DBEAFE; color:#1E40AF; font-size:10px; font-weight:600; padding:2px 8px; border-radius:20px;">En cours...</span>
                            @elseif($export->status === 'done')
                                <span style="background:#E5F5ED; color:#005C2B; font-size:10px; font-weight:600; padding:2px 8px; border-radius:20px;">Prêt</span>
                            @else
                                <span style="background:#FDE8E8; color:#7F1D1D; font-size:10px; font-weight:600; padding:2px 8px; border-radius:20px;" title="{{ $export->error }}">Échec</span>
                            @endif
                        </div>
                        @if($export->status === 'done')
                            <button wire:click="downloadExport({{ $export->id }})"
                                    style="background:#1B2F6E; color:#fff; font-size:11px; font-weight:600; padding:5px 12px; border-radius:6px; border:none; cursor:pointer;">
                                Télécharger
                            </button>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    {{-- ÉTAT INITIAL --}}
    @if(!$searched)
        <div style="text-align:center; padding:60px 20px; background:#fff; border:1px solid #e5e7eb; border-radius:10px;">
            <div style="width:52px; height:52px; background:#E5F5ED; border-radius:14px; display:flex; align-items:center; justify-content:center; margin:0 auto 14px;">
                <svg width="26" height="26" viewBox="0 0 24 24" fill="none">
                    <circle cx="10" cy="10" r="7" stroke="#00843D" stroke-width="1.5"/>
                    <path d="M15.5 15.5L20 20" stroke="#00843D" stroke-width="1.5" stroke-linecap="round"/>
                </svg>
            </div>
            <p style="font-size:14px; font-weight:600; color:#111827; margin-bottom:4px;">Lancez une recherche</p>
            <p style="font-size:12px; color:#9ca3af;">Renseignez au moins un critère puis cliquez sur <strong>Rechercher</strong>.</p>
        </div>

    {{-- RÉSULTATS --}}
    @else
        <div style="background:#fff; border:1px solid #e5e7eb; border-radius:10px; overflow:hidden;">

            <div style="padding:12px 16px; border-bottom:1px solid #e5e7eb; display:flex; align-items:center; justify-content:space-between;">
                <p style="font-size:13px; font-weight:600; color:#111827;">Résultats</p>
                <span style="background:#E5F5ED; color:#005C2B; font-size:11px; font-weight:600; padding:3px 10px; border-radius:20px;">
                    {{ $transactions->total() }} transaction(s) trouvée(s)
                </span>
            </div>

            <div style="overflow-x:auto;">
                <table style="width:100%; border-collapse:collapse; font-size:12px;">
                    <thead>
                        <tr style="background:#F9FAF9;">
                            <th style="padding:10px 14px; text-align:left; color:#6b7280; font-weight:500; border-bottom:1px solid #e5e7eb; white-space:nowrap;">#</th>
                            <th style="padding:10px 14px; text-align:left; color:#6b7280; font-weight:500; border-bottom:1px solid #e5e7eb; white-space:nowrap;">Date</th>
                            <th style="padding:10px 14px; text-align:left; color:#6b7280; font-weight:500; border-bottom:1px solid #e5e7eb; white-space:nowrap;">TRANSACTION_ID</th>
                            <th style="padding:10px 14px; text-align:left; color:#6b7280; font-weight:500; border-bottom:1px solid #e5e7eb; white-space:nowrap;">Statut</th>
                            <th style="padding:10px 14px; text-align:left; color:#6b7280; font-weight:500; border-bottom:1px solid #e5e7eb; white-space:nowrap;">Canal</th>
                            <th style="padding:10px 14px; text-align:left; color:#6b7280; font-weight:500; border-bottom:1px solid #e5e7eb; white-space:nowrap;">reason</th>
                            <th style="padding:10px 14px; text-align:left; color:#6b7280; font-weight:500; border-bottom:1px solid #e5e7eb; white-space:nowrap;">Transaction Type</th>
                            <th style="padding:10px 14px; text-align:left; color:#6b7280; font-weight:500; border-bottom:1px solid #e5e7eb; white-space:nowrap;">Debit Party</th>
                            <th style="padding:10px 14px; text-align:left; color:#6b7280; font-weight:500; border-bottom:1px solid #e5e7eb; white-space:nowrap;">Credit Party</th>
                            <th style="padding:10px 14px; text-align:left; color:#6b7280; font-weight:500; border-bottom:1px solid #e5e7eb; white-space:nowrap;">Debit Balance</th>
                            <th style="padding:10px 14px; text-align:left; color:#6b7280; font-weight:500; border-bottom:1px solid #e5e7eb; white-space:nowrap;">Credit Balance</th>
                            <th style="padding:10px 14px; text-align:left; color:#6b7280; font-weight:500; border-bottom:1px solid #e5e7eb; white-space:nowrap;">Amount</th>
                            <th style="padding:10px 14px; text-align:left; color:#6b7280; font-weight:500; border-bottom:1px solid #e5e7eb; white-space:nowrap;">Fee</th>
                            <th style="padding:10px 14px; text-align:left; color:#6b7280; font-weight:500; border-bottom:1px solid #e5e7eb; white-space:nowrap;">Com</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($transactions as $transaction)
                            <tr style="border-bottom:1px solid #f3f4f6;"
                                onmouseover="this.style.background='#F9FCF9'"
                                onmouseout="this.style.background='transparent'">

                                <td style="padding:10px 14px; color:#6b7280;">{{ $transactions->firstItem() + $loop->index }}</td>

                                <td style="padding:10px 14px; color:#6b7280;">
                                    {{ \Carbon\Carbon::parse($transaction->transaction_initiated_time)->format('d/m/Y H:i') }}
                                </td>

                                <td style="padding:10px 14px; color:#6b7280; font-family:monospace; font-size:11px;">
                                    {{ $transaction->transaction_id }}
                                </td>

                                <td style="padding:10px 14px;">
                                    @if($transaction->status == 'Completed')
                                        <span style="background:#E5F5ED; color:#005C2B; font-size:10px; font-weight:600; padding:2px 8px; border-radius:12px;">Completed</span>
                                    @elseif($transaction->status == 'Cancelled')
                                        <span style="background:#FDECEA; color:#7F1D1D; font-size:10px; font-weight:600; padding:2px 8px; border-radius:12px;">Cancelled</span>
                                    @elseif($transaction->status == 'Authorized')
                                        <span style="background:#FEF3C7; color:#92400E; font-size:10px; font-weight:600; padding:2px 8px; border-radius:12px;">Pending</span>
                                    @else
                                        <span style="background:#FDECEA; color:#7F1D1D; font-size:10px; font-weight:600; padding:2px 8px; border-radius:12px;">Declined</span>
                                    @endif
                                </td>

                                <td style="padding:10px 14px; color:#6b7280;">
                                    {{ $transaction->channel ?? '—' }}
                                </td>

                                <td style="padding:10px 14px; color:#111827; font-weight:500;">
                                    {{ $transaction->reasonType?->reason_name ?? '—' }}
                                </td>

                                <td style="padding:10px 14px;">
                                    @if($transaction->transactionType)
                                        <span style="background:#E8ECF8; color:#1B2F6E; font-size:10px; font-weight:600; padding:2px 8px; border-radius:12px; white-space:nowrap;">
                                            {{ $transaction->transactionType->txn_type_name }}
                                        </span>
                                    @else
                                        <span style="color:#9ca3af;">{{ $transaction->txn_type_name }}</span>
                                    @endif
                                </td>

                                <td style="padding:10px 14px; color:#374151;">{{ $transaction->debit_party_identifier }}</td>
                                <td style="padding:10px 14px; color:#374151;">{{ $transaction->credit_party_identifier }}</td>
                                <td style="padding:10px 14px; color:#374151;">{{ number_format($transaction->balance_before_debit * 100, 0, ',', ' ') }} / {{number_format($transaction->balance_after_debit * 100, 0, ',', ' ')  }}</td>
                                <td style="padding:10px 14px; color:#374151;">{{ number_format($transaction->balance_before_credit * 100, 0, ',', ' ') }} / {{number_format($transaction->balance_after_credit * 100, 0, ',', ' ') }}</td>
                                <td style="padding:10px 14px; color:#374151;">{{ number_format($transaction->actual_amount * 100, 0, ',', ' ') }}</td>
                                <td style="padding:10px 14px; color:#374151;">{{ number_format($transaction->charge_amount * 100, 0, ',', ' ') }}</td>
                                <td style="padding:10px 14px; color:#374151;">{{ number_format($transaction->commission_amount * 100, 0, ',', ' ')  }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="14" style="padding:40px; text-align:center; color:#9ca3af; font-size:13px;">
                                    Aucune transaction trouvée pour ces critères.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if($transactions->hasPages())
                <div style="padding:12px 16px; border-top:1px solid #e5e7eb;">
                    {{ $transactions->links() }}
                </div>
            @endif
        </div>
    @endif

    <script>
        const EXCEL_LIMIT = 10000;

        function lancerExport(total) {
            if (total <= EXCEL_LIMIT) {
                Swal.fire({
                    title: 'Export Excel',
                    html: `<span style="font-size:13px;color:#6b7280;">
                                <strong style="color:#111827;">${total.toLocaleString('fr-FR')}</strong> lignes seront exportées.
                           </span>`,
                    icon: 'question',
                    showCancelButton: true,
                    confirmButtonText: 'Exporter Excel',
                    cancelButtonText: 'Annuler',
                    confirmButtonColor: '#1B2F6E',
                    cancelButtonColor: '#6b7280',
                    reverseButtons: true,
                }).then(result => {
                    if (!result.isConfirmed) return;
                    lancerTelechargement('excel');
                });
            } else {
                Swal.fire({
                    title: 'Fichier trop volumineux pour Excel',
                    html: `
                        <div style="font-size:13px; color:#6b7280; line-height:1.6;">
                            <strong style="color:#111827;">${total.toLocaleString('fr-FR')}</strong> lignes détectées.<br>
                            Excel est limité à <strong>10 000 lignes</strong>.<br><br>
                            Voulez-vous exporter en <strong style="color:#1B2F6E;">CSV</strong> à la place ?
                        </div>
                    `,
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonText: 'Exporter CSV',
                    cancelButtonText: 'Annuler',
                    confirmButtonColor: '#1B2F6E',
                    cancelButtonColor: '#6b7280',
                    reverseButtons: true,
                }).then(result => {
                    if (!result.isConfirmed) return;
                    lancerTelechargement('csv');
                });
            }
        }

        function lancerTelechargement(format) {
            Swal.fire({
                title: 'Envoi de la demande...',
                text: `Mise en file d'attente de l'export ${format.toUpperCase()}.`,
                allowOutsideClick: false,
                showConfirmButton: false,
                didOpen: () => {
                    Swal.showLoading();

                    const method    = format === 'excel' ? 'exportExcel' : 'exportCsv';
                    const component = Livewire.find(
                        document.querySelector('[wire\\:id]').getAttribute('wire:id')
                    );

                    component.call(method)
                        .then(() => {
                            Swal.fire({
                                title: 'Export lancé !',
                                text: `Le fichier ${format.toUpperCase()} se génère en arrière-plan — retrouvez-le dans "Mes exports récents" dès qu'il est prêt.`,
                                icon: 'success',
                                confirmButtonColor: '#1B2F6E',
                                timer: 3500,
                                timerProgressBar: true,
                            });
                        })
                        .catch(() => {
                            Swal.fire({
                                title: 'Erreur',
                                text: "Une erreur est survenue lors de la mise en file d'attente de l'export.",
                                icon: 'error',
                                confirmButtonColor: '#E24B4A',
                            });
                        });
                }
            });
        }
    </script>
</div>
</div>