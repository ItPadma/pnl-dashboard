@extends('layouts.master')

@section('title', 'PNL - Pajak Masukan - Reguler')

@section('style')
    <link rel="stylesheet" href="{{ asset('assets/css/daterangepicker.css') }}">
    <style>
        .tabel-pembelian th,
        .tabel-pembelian td {
            white-space: nowrap;
        }

        /* The theme shrinks the empty search field of select2, which hides its placeholder */
        .select2-search--inline:only-child,
        .select2-search--inline:only-child .select2-search__field {
            width: 100% !important;
        }
    </style>
@endsection

@section('content')
    <div class="container">
        <div class="page-inner">
            <div class="page-header">
                <h3 class="fw-bold mb-3">Pajak Masukan</h3>
                <ul class="breadcrumbs mb-3">
                    <li class="nav-home">
                        <a href="/">
                            <i class="icon-home"></i>
                        </a>
                    </li>
                    <li class="separator">
                        <i class="icon-arrow-right"></i>
                    </li>
                    <li class="nav-item">
                        <a href="#">Reguler</a>
                    </li>
                    <li class="separator">
                        <i class="icon-arrow-right"></i>
                    </li>
                    <li class="nav-item">
                        <a href="#">Pajak Masukan</a>
                    </li>
                </ul>
            </div>

            <div class="row">
                @foreach (['pt' => 'PT', 'brand' => 'BRAND', 'depo' => 'DEPO'] as $filter => $label)
                    <div class="col-md-3 col-sm-12">
                        <div class="form-group form-group-default">
                            <label for="filter_{{ $filter }}">{{ $label }}</label>
                            <select class="form-select filter-pilihan" id="filter_{{ $filter }}" multiple></select>
                        </div>
                    </div>
                @endforeach
                <div class="col-md-3 col-sm-12">
                    <div class="form-group form-group-default">
                        <label for="filter_periode">PERIODE</label>
                        <input type="text" class="form-control" id="filter_periode" autocomplete="off"
                            value="{{ now()->startOfMonth()->format('d/m/Y') }} - {{ now()->format('d/m/Y') }}">
                    </div>
                </div>
            </div>

            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                <small class="text-muted">
                    Periode memakai tanggal faktur, atau tanggal terima barang untuk Belum Ada Faktur.<br>
                    Data Bosnet terakhir ditarik: <span id="terakhir-ditarik">memuat...</span>
                </small>
                <div class="d-flex flex-wrap gap-2">
                    @if ($bolehTarik)
                        <button type="button" class="btn btn-sm btn-secondary" id="btn-sync"
                            title="Menarik ulang data periode yang dipilih, paling lama 6 bulan">
                            <i class="fas fa-sync-alt"></i> Tarik dari Bosnet
                        </button>
                    @endif
                    <div class="dropdown">
                        <button type="button" class="btn btn-sm btn-success dropdown-toggle" id="btn-export"
                            data-bs-toggle="dropdown" aria-expanded="false">
                            <i class="fas fa-file-excel"></i> <span>Export Excel</span>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="btn-export">
                            <li><button type="button" class="dropdown-item" data-export="tab">Tab yang dibuka</button></li>
                            <li><button type="button" class="dropdown-item" data-export="all">Semua tab</button></li>
                        </ul>
                    </div>
                    <button type="button" class="btn btn-sm btn-primary" id="btn-apply-filter">
                        <i class="fas fa-check"></i> Filter
                    </button>
                </div>
            </div>

            <ul class="nav nav-tabs" role="tablist">
                @foreach ($kategori as $kode => $label)
                    <li class="nav-item" role="presentation">
                        <a class="nav-link @if ($loop->first) active @endif" id="tab-{{ $kode }}"
                            data-bs-toggle="tab" data-kategori="{{ $kode }}" href="#panel-{{ $kode }}" role="tab"
                            aria-controls="panel-{{ $kode }}" aria-selected="{{ $loop->first ? 'true' : 'false' }}">
                            {{ $label }} <span class="badge bg-secondary" id="jumlah-{{ $kode }}">-</span>
                        </a>
                    </li>
                @endforeach
            </ul>
            <div class="tab-content pt-3">
                @foreach ($kategori as $kode => $label)
                    <div class="tab-pane @if ($loop->first) active @endif" id="panel-{{ $kode }}"
                        role="tabpanel" aria-labelledby="tab-{{ $kode }}">
                        <table class="table table-striped table-bordered table-hover tabel-pembelian w-100"
                            id="table-{{ $kode }}">
                            <thead>
                                <tr>
                                    @foreach ($kolom as $judul)
                                        <th>{{ $judul }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                        </table>
                    </div>
                @endforeach
            </div>
        </div>
    </div>
@endsection

@section('script')
    <script src="{{ asset('assets/js/plugin/moment/moment.min.js') }}"></script>
    <script src="{{ asset('assets/js/plugin/daterangepicker/daterangepicker.min.js') }}"></script>
    @include('pnl.reguler.pajak-masukan.script')
@endsection
