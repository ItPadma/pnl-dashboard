<script>
    $(function() {
        const URL_DATA = @json(route('pnl.reguler.pajak-masukan.data'));
        const URL_COUNT = @json(route('pnl.reguler.pajak-masukan.count'));
        const URL_OPTIONS = @json(route('pnl.reguler.pajak-masukan.options'));
        const URL_EXPORT = @json(route('pnl.reguler.pajak-masukan.export'));
        const HEADERS = {
            'X-CSRF-TOKEN': @json(csrf_token()),
            'Accept': 'application/json'
        };

        const KOLOM = @json(array_keys($kolom));
        const ANGKA = ['qty_pcs', 'hargasatuan_sblm_ppn', 'hargatotal_sblm_ppn', 'disc', 'dpp', 'dpp_lain', 'ppn'];
        const TANGGAL = ['tgl_faktur_pajak', 'tgl_po', 'tgl_terima'];

        const tabel = {};
        // Tabs whose rows are older than the applied filter
        let usang = new Set();
        // Filter of the last click on Filter, so that paging and export match the rows on screen
        let filter = bacaFilter();

        $.fn.dataTable.ext.errMode = 'none';

        function bacaFilter() {
            return {
                pt: $('#filter_pt').val(),
                brand: $('#filter_brand').val(),
                depo: $('#filter_depo').val(),
                periode: $('#filter_periode').val()
            };
        }

        const SESI_HABIS = 'Sesi sudah habis. Muat ulang halaman lalu login lagi.';

        function pesanGagal(body, status, bawaan) {
            if (status === 401 || status === 419) {
                return SESI_HABIS;
            }
            if (status === 429) {
                return 'Terlalu sering. Tunggu satu menit lalu coba lagi.';
            }
            const kesalahan = Object.values(body?.errors ?? {}).flat();

            return kesalahan[0] ?? (status === 403 && body?.message ? body.message : bawaan);
        }

        function kirim(url, data) {
            return $.ajax({
                url: url,
                type: 'POST',
                data: data,
                headers: HEADERS
            });
        }

        function tabAktif() {
            return $('.nav-tabs .nav-link.active').data('kategori');
        }

        function definisiKolom(nama) {
            const teks = $.fn.dataTable.render.text().display;
            const kolom = {
                data: nama,
                orderable: nama !== 'keterangan',
                render: teks
            };

            if (ANGKA.includes(nama)) {
                kolom.className = 'text-end';
                kolom.render = (nilai) => nilai === null ? '' : Number(nilai).toLocaleString('id-ID', {
                    maximumFractionDigits: 2
                });
            } else if (TANGGAL.includes(nama)) {
                kolom.render = (nilai) => nilai ? moment(nilai, 'YYYY-MM-DD').format('DD/MM/YYYY') : '';
            }

            return kolom;
        }

        function buatTabel(kategori) {
            tabel[kategori] = $(`#table-${kategori}`).DataTable({
                processing: true,
                serverSide: true,
                // Only the table scrolls sideways, not the search box and the page buttons
                dom: "<'row'<'col-sm-6'l><'col-sm-6'f>><'table-responsive'tr><'row'<'col-sm-5'i><'col-sm-7'p>>",
                searchDelay: 500,
                pageLength: 25,
                lengthMenu: [10, 25, 50, 100, 500],
                order: [
                    [KOLOM.indexOf(kategori === 'belum_faktur' ? 'tgl_terima' : 'tgl_faktur_pajak'), 'desc']
                ],
                columns: KOLOM.map(definisiKolom),
                ajax: {
                    url: URL_DATA,
                    type: 'POST',
                    headers: HEADERS,
                    data: (d) => ({
                        draw: d.draw,
                        start: d.start,
                        length: d.length,
                        order: d.order,
                        // Only the sorted column is needed; all 33 would make the request very long
                        columns: Object.fromEntries(d.order.map((o) => [o.column, {
                            data: KOLOM[o.column]
                        }])),
                        search: {
                            value: d.search.value
                        },
                        kategori: kategori,
                        ...filter
                    }),
                    error: function(xhr) {
                        if (xhr.statusText === 'abort') {
                            return;
                        }
                        $(`#table-${kategori}_processing`).hide();
                        toastr.error(pesanGagal(xhr.responseJSON, xhr.status,
                            'Data gagal dimuat. Klik Filter untuk mencoba lagi.'), 'Pajak Masukan');
                    }
                },
                language: {
                    processing: 'Memuat data...',
                    thousands: '.',
                    decimal: ',',
                    search: 'Cari:',
                    lengthMenu: 'Tampilkan _MENU_ baris',
                    info: '_START_ - _END_ dari _TOTAL_ baris',
                    infoEmpty: '0 baris',
                    infoFiltered: '',
                    emptyTable: 'Tidak ada pembelian untuk filter ini. Ubah periode atau filter lain.',
                    zeroRecords: 'Tidak ada baris yang cocok. Ubah kata pencarian, periode atau filter lain.',
                    paginate: {
                        previous: 'Sebelumnya',
                        next: 'Berikutnya'
                    }
                }
            });
        }

        function tampilkanTab(kategori) {
            if (!tabel[kategori]) {
                buatTabel(kategori);
            } else if (usang.has(kategori)) {
                tabel[kategori].ajax.reload();
            }
            usang.delete(kategori);
        }

        function muatJumlah() {
            const badge = $('[id^="jumlah-"]').text('...');
            const diminta = filter;

            kirim(URL_COUNT, filter).done((response) => {
                // Ignore the answer to a filter that has been replaced since
                if (diminta === filter) {
                    $.each(response.data, (kategori, jumlah) => $(`#jumlah-${kategori}`).text(jumlah.toLocaleString('id-ID')));
                }
            }).fail(() => badge.text('-'));
        }

        function muatPilihan() {
            kirim(URL_OPTIONS, {}).done(({
                data
            }) => {
                ['pt', 'brand', 'depo'].forEach((nama) => {
                    const select = $(`#filter_${nama}`);
                    const dipilih = select.val();
                    select.empty().append(data[nama].map((nilai) => new Option(nilai, nilai))).val(dipilih);
                    select.trigger('change');
                });
                $('#terakhir-ditarik').text(data.terakhir_ditarik ?? 'belum pernah');
            }).fail((xhr) => {
                $('#terakhir-ditarik').text('tidak diketahui');
                toastr.error(pesanGagal(xhr.responseJSON, xhr.status,
                    'Pilihan filter gagal dimuat. Muat ulang halaman.'), 'Pajak Masukan');
            });
        }

        function terapkanFilter() {
            filter = bacaFilter();
            usang = new Set(Object.keys(tabel));
            tampilkanTab(tabAktif());
            muatJumlah();
        }

        async function unduh(kategori) {
            const tombol = $('#btn-export').prop('disabled', true);
            const label = tombol.find('span').text('Menyiapkan file...');

            try {
                const response = await fetch(`${URL_EXPORT}?${$.param({ ...filter, kategori: kategori })}`, {
                    headers: HEADERS
                });
                // An expired session is redirected to the login page, which must not be saved as Excel
                if (response.redirected) {
                    throw new Error(SESI_HABIS);
                }
                if (!response.ok) {
                    throw new Error(pesanGagal(await response.json().catch(() => null), response.status,
                        'File Excel gagal dibuat. Coba periode yang lebih pendek.'));
                }

                const nama = response.headers.get('Content-Disposition')?.match(/filename="?([^";]+)/)?.[1];
                const tautan = document.createElement('a');
                tautan.href = URL.createObjectURL(await response.blob());
                tautan.download = nama ?? 'pajak_masukan.xlsx';
                tautan.click();
                setTimeout(() => URL.revokeObjectURL(tautan.href), 60000);
            } catch (error) {
                toastr.error(error instanceof TypeError ? 'Server tidak bisa dihubungi.' : error.message, 'Pajak Masukan');
            } finally {
                tombol.prop('disabled', false);
                label.text('Export Excel');
            }
        }

        $('.filter-pilihan').select2({
            width: '100%',
            placeholder: 'Semua',
            allowClear: true
        });

        $('#filter_periode').daterangepicker({
            showDropdowns: true,
            opens: 'left',
            minDate: moment('2024-01-01'),
            maxDate: moment(),
            ranges: {
                'Bulan ini': [moment().startOf('month'), moment()],
                'Bulan lalu': [moment().subtract(1, 'month').startOf('month'), moment().subtract(1, 'month').endOf('month')],
                '3 bulan terakhir': [moment().subtract(2, 'month').startOf('month'), moment()]
            },
            locale: {
                format: 'DD/MM/YYYY',
                applyLabel: 'Pilih',
                cancelLabel: 'Batal',
                customRangeLabel: 'Pilih tanggal',
                daysOfWeek: ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'],
                monthNames: ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September',
                    'Oktober', 'November', 'Desember'
                ]
            }
        });

        $('#btn-apply-filter').on('click', () => {
            muatPilihan();
            terapkanFilter();
        });
        $('.nav-tabs a[data-kategori]').on('shown.bs.tab', (e) => tampilkanTab($(e.target).data('kategori')));
        $('[data-export]').on('click', (e) => unduh($(e.currentTarget).data('export') === 'all' ? 'all' : tabAktif()));

        @if ($bolehTarik)
        $('#btn-sync').on('click', function() {
            const tombol = $(this).prop('disabled', true);

            kirim(@json(route('pnl.reguler.pajak-masukan.sync')), {
                periode: $('#filter_periode').val()
            }).done((response) => toastr.info(response.message, 'Pajak Masukan')).fail((xhr) => {
                toastr.error(pesanGagal(xhr.responseJSON, xhr.status, 'Tarik data gagal dimulai. Coba lagi.'),
                    'Pajak Masukan');
            }).always(() => tombol.prop('disabled', false));
        });
        @endif

        muatPilihan();
        terapkanFilter();
    });
</script>
