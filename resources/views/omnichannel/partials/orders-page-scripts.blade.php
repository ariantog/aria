<script>
document.addEventListener('alpine:init', () => {
    Alpine.data('omnichannelOrdersPage', (config) => ({
        expandedKey: null,
        openInfoKey: null,
        expandedId: null,
        detailHtml: {},
        loadingKey: null,
        pageRows: config.pageRows ?? [],
        canReprintAwb: config.canReprintAwb ?? false,
        canMarkFinished: config.canMarkFinished ?? false,
        isEventsView: config.isEventsView ?? false,
        awbPrinting: false,
        awbRequesting: false,
        awbMarkingReady: false,
        awbClearingReadyToShip: false,
        markingOrderFinished: false,
        refreshingStatus: false,
        finishWithoutSell: false,
        finishWarningTexts: config.finishWarningTexts ?? {},
        finishDialogRow: null,
        awbRequestSafetyTimer: null,
        selected: {},
        init() {
            this.resetAwbToolbarBusy();
            window.addEventListener('pageshow', () => {
                this.resetAwbToolbarBusy();
                this.finishWithoutSell = false;
                this.finishDialogRow = null;
            });
        },
        resetAwbToolbarBusy() {
            if (this.awbRequestSafetyTimer !== null) {
                window.clearTimeout(this.awbRequestSafetyTimer);
                this.awbRequestSafetyTimer = null;
            }
            this.awbRequesting = false;
            this.awbPrinting = false;
            this.awbMarkingReady = false;
            this.awbClearingReadyToShip = false;
            this.markingOrderFinished = false;
            this.refreshingStatus = false;
        },
        rowAwbSelectable(row) {
            return this.canReprintAwb || !row.awb_printed;
        },
        rowCourierHandoffEligible(row) {
            return !!row.courier_handoff_eligible;
        },
        rowBulkSelectable(row) {
            return this.rowAwbSelectable(row) || this.rowCourierHandoffEligible(row) || this.rowMarkFinishedEligible(row)
                || this.rowStatusCheckable(row);
        },
        rowStatusCheckable(row) {
            return !!row.status_checkable;
        },
        statusCheckableSelectedCount() {
            return Object.values(this.selected).filter((row) => this.rowStatusCheckable(row)).length;
        },
        rowAwbDownloadable(row) {
            if (!row || !row.awb_ready) {
                return false;
            }

            return this.canReprintAwb || !row.awb_printed;
        },
        awbDownloadableSelectedCount() {
            return Object.values(this.selected).filter((row) => this.rowAwbDownloadable(row)).length;
        },
        canSubmitAwbDownload() {
            return this.awbDownloadableSelectedCount() > 0;
        },
        rowCheckboxTitle(channel, orderRef) {
            const row = this.rowFromPage(channel, orderRef);
            if (!row || !row.awb_printed || this.canReprintAwb) {
                return '';
            }
            if (this.rowCourierHandoffEligible(row)) {
                return 'AWB sudah dicetak — masih bisa tandai diserahkan kurir';
            }
            if (this.rowMarkFinishedEligible(row)) {
                return 'AWB sudah dicetak — masih bisa tandai selesai';
            }
            if (this.rowStatusCheckable(row)) {
                return 'AWB sudah dicetak — masih bisa ambil status terbaru';
            }

            return 'AWB sudah dicetak — hubungi admin untuk cetak ulang';
        },
        rowMarkReadyEligible(row) {
            return row.channel === 'shopee' && row.awb_requested && !row.awb_scanned;
        },
        rowClearReadyToShipEligible(row) {
            return this.rowCourierHandoffEligible(row);
        },
        rowMarkFinishedEligible(row) {
            return this.canMarkFinished && row.mark_finished_eligible && !row.ops_manually_finished;
        },
        finishWithoutSellCount() {
            return Object.values(this.selected)
                .filter((row) => this.rowMarkFinishedEligible(row) && row.finish_mode === 'without_sell').length;
        },
        rowKey(channel, orderRef) {
            return channel + ':' + orderRef;
        },
        selectionKey(row) {
            return row.channel + ':' + row.order_ref;
        },
        rowFromPage(channel, orderRef) {
            return this.pageRows.find((row) => row.channel === channel && row.order_ref === orderRef) ?? null;
        },
        isRowSelected(channel, orderRef) {
            const row = this.rowFromPage(channel, orderRef);
            return row ? !!this.selected[this.selectionKey(row)] : false;
        },
        toggleRowSelection(channel, orderRef) {
            const row = this.rowFromPage(channel, orderRef);
            if (!row || !this.rowBulkSelectable(row)) {
                return;
            }
            const k = this.selectionKey(row);
            if (this.selected[k]) {
                delete this.selected[k];
            } else {
                this.selected[k] = row;
            }
        },
        selectedCount() {
            return Object.keys(this.selected).length;
        },
        selectablePageRows() {
            return this.pageRows.filter((row) => this.rowBulkSelectable(row));
        },
        allPageSelected() {
            const selectable = this.selectablePageRows();
            if (selectable.length === 0) {
                return false;
            }
            return selectable.every((row) => this.isRowSelected(row.channel, row.order_ref));
        },
        toggleSelectAllPage() {
            const selectable = this.selectablePageRows();
            if (this.allPageSelected()) {
                selectable.forEach((row) => delete this.selected[this.selectionKey(row)]);
            } else {
                selectable.forEach((row) => { this.selected[this.selectionKey(row)] = row; });
            }
        },
        appendAwbRowsToForm(form, rowFilter, keepSelectionOrder = false) {
            form.querySelectorAll('[data-awb-dynamic]').forEach((el) => el.remove());
            let rows = Object.values(this.selected);
            if (typeof rowFilter === 'function') {
                rows = rows.filter((row) => rowFilter(row));
            }
            if (!keepSelectionOrder) {
                rows = rows.sort((a, b) => {
                    const left = (a.channel ?? '') + ':' + (a.order_ref ?? '');
                    const right = (b.channel ?? '') + ':' + (b.order_ref ?? '');

                    return left.localeCompare(right);
                });
            }
            if (rows.length === 0) {
                alert('Pilih minimal satu baris order.');
                return false;
            }
            rows.forEach((row, index) => {
                ['channel', 'order_ref', 'shop_ref'].forEach((field) => {
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = 'rows[' + index + '][' + field + ']';
                    input.value = row[field] ?? '';
                    input.setAttribute('data-awb-dynamic', '1');
                    form.appendChild(input);
                });
            });
            return true;
        },
        submitAwbRequest(e) {
            e.preventDefault();
            const form = this.$refs.awbRequestForm;
            if (!form || !this.appendAwbRowsToForm(form)) {
                return;
            }
            this.resetAwbToolbarBusy();
            this.awbRequesting = true;
            if (this.awbRequestSafetyTimer !== null) {
                window.clearTimeout(this.awbRequestSafetyTimer);
            }
            this.awbRequestSafetyTimer = window.setTimeout(() => {
                this.awbRequesting = false;
                this.awbRequestSafetyTimer = null;
            }, 120000);
            form.submit();
        },
        parseContentDispositionFilename(disposition) {
            if (!disposition) {
                return null;
            }
            const utfMatch = /filename\*=UTF-8''([^;]+)/i.exec(disposition);
            if (utfMatch && utfMatch[1]) {
                try {
                    return decodeURIComponent(utfMatch[1].trim());
                } catch (e) {
                    return utfMatch[1].trim();
                }
            }
            const plainMatch = /filename="?([^";\n]+)"?/i.exec(disposition);
            return plainMatch && plainMatch[1] ? plainMatch[1].trim() : null;
        },
        triggerBlobDownload(blob, filename) {
            const url = URL.createObjectURL(blob);
            const link = document.createElement('a');
            link.href = url;
            link.download = filename;
            link.rel = 'noopener';
            document.body.appendChild(link);
            link.click();
            link.remove();
            window.setTimeout(() => URL.revokeObjectURL(url), 1000);
        },
        async submitAwbDownload(e) {
            e.preventDefault();
            const form = this.$refs.awbDownloadForm;
            const downloadable = (row) => this.rowAwbDownloadable(row);
            if (!form || !this.appendAwbRowsToForm(form, downloadable, true)) {
                return;
            }
            const skipped = Object.values(this.selected).length - this.awbDownloadableSelectedCount();
            if (skipped > 0) {
                const ok = confirm(
                    skipped + ' baris terpilih bukan unduhan AWB (belum siap / sudah cetak) — hanya yang bisa diunduh yang dikirim. Lanjut?',
                );
                if (!ok) {
                    return;
                }
            }
            this.awbPrinting = true;
            try {
                const res = await fetch(form.action, {
                    method: 'POST',
                    body: new FormData(form),
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/pdf, application/zip, application/octet-stream',
                    },
                    credentials: 'same-origin',
                    redirect: 'manual',
                });
                if (res.type === 'opaqueredirect' || (res.status >= 300 && res.status < 400)) {
                    const location = res.headers.get('Location');
                    window.location.href = location || window.location.href;
                    return;
                }
                const contentType = (res.headers.get('content-type') || '').toLowerCase();
                const isFile = res.ok && (
                    contentType.includes('application/pdf')
                    || contentType.includes('application/zip')
                    || contentType.includes('application/octet-stream')
                );
                if (isFile) {
                    const blob = await res.blob();
                    let filename = this.parseContentDispositionFilename(res.headers.get('content-disposition'));
                    if (!filename) {
                        filename = contentType.includes('zip') ? 'omnichannel-awb.zip' : 'omnichannel-awb.pdf';
                    }
                    this.triggerBlobDownload(blob, filename);
                    window.location.reload();
                    return;
                }
                if (!res.ok) {
                    alert('Gagal mengunduh AWB. Coba lagi atau pilih lebih sedikit order.');
                    this.awbPrinting = false;
                    return;
                }
                window.location.reload();
            } catch (err) {
                alert('Gagal mengunduh AWB. Coba lagi atau pilih lebih sedikit order.');
                this.awbPrinting = false;
            }
        },
        submitMarkAwbReady(e) {
            e.preventDefault();
            const form = this.$refs.awbMarkReadyForm;
            if (!form || !this.appendAwbRowsToForm(form)) {
                return;
            }
            const rows = Object.values(this.selected);
            const notEligible = rows.filter((row) => !this.rowMarkReadyEligible(row));
            if (notEligible.length > 0) {
                const ok = confirm(
                    notEligible.length + ' order tidak memenuhi syarat (Shopee, sudah Minta AWB, belum discan) — akan dilewati. Lanjut?',
                );
                if (!ok) {
                    return;
                }
            }
            if (!confirm('Lewati scan barcode dan pindahkan order terpilih ke Siap kirim?')) {
                return;
            }
            this.awbMarkingReady = true;
            form.submit();
        },
        submitClearReadyToShip(e) {
            e.preventDefault();
            const form = this.$refs.awbClearReadyForm;
            if (!form || !this.appendAwbRowsToForm(form)) {
                return;
            }
            const rows = Object.values(this.selected);
            const notEligible = rows.filter((row) => !this.rowClearReadyToShipEligible(row));
            if (notEligible.length > 0) {
                const ok = confirm(
                    notEligible.length + ' order tidak didukung untuk penyerahan kurir (batal/belum bayar) — akan dilewati. Lanjut?',
                );
                if (!ok) {
                    return;
                }
            }
            if (!confirm('Tandai terpilih sudah diserahkan kurir dan keluarkan dari Siap kirim?')) {
                return;
            }
            this.awbClearingReadyToShip = true;
            form.submit();
        },
        submitRefreshStatus(e) {
            e.preventDefault();
            const form = this.$refs.refreshStatusForm;
            if (!form || !this.appendAwbRowsToForm(form, (row) => this.rowStatusCheckable(row))) {
                return;
            }
            this.refreshingStatus = true;
            form.submit();
        },
        submitMarkOrderFinished(e) {
            e.preventDefault();
            const form = this.$refs.markOrderFinishedForm;
            if (!form || !this.appendAwbRowsToForm(form)) {
                return;
            }
            const rows = Object.values(this.selected);
            const eligible = rows.filter((row) => this.rowMarkFinishedEligible(row));
            const withoutSell = this.finishWithoutSellCount();
            const toCheck = eligible.filter((row) => row.finish_mode === 'check').length;
            const closing = eligible.length - toCheck - (this.finishWithoutSell ? 0 : withoutSell);
            if (closing + toCheck === 0) {
                alert(
                    withoutSell > 0
                        ? 'Order terpilih belum punya SELL. Kalau barangnya sudah keluar, selesaikan errornya (stok, SKU atau gudang) supaya SELL diposting otomatis, atau centang "Tutup tanpa SELL".'
                        : 'Order terpilih tidak memenuhi syarat tandai selesai.',
                );
                return;
            }
            const lines = ['Tandai ' + (closing + toCheck) + ' order selesai? Tidak ada SELL / retur yang diposting.'];
            if (this.finishWithoutSell && withoutSell > 0) {
                lines.push(withoutSell + ' order ditutup TANPA SELL: penjualannya tidak akan tercatat otomatis.');
            }
            if (toCheck > 0) {
                lines.push(toCheck + ' order belum dikirim: dicek dulu ke marketplace, hanya hilang kalau sudah batal.');
            }
            const skipped = rows.length - closing - toCheck;
            if (skipped > 0) {
                lines.push(skipped + ' order lain dilewati (belum punya SELL atau tidak memenuhi syarat).');
            }
            if (!confirm(lines.join('\n\n'))) {
                return;
            }
            this.markingOrderFinished = true;
            form.submit();
        },
        // "Tandai selesai" on one row: opens the warning first, confirmFinishDialog() sends the order.
        finishOneOrder(channel, orderRef) {
            const row = this.rowFromPage(channel, orderRef);
            if (!row || !this.$refs.markOrderFinishedForm || !this.rowMarkFinishedEligible(row) || this.markingOrderFinished) {
                return;
            }
            this.finishDialogRow = row;
            // Enter on a freshly opened dialog must not close the order.
            this.$nextTick(() => {
                if (this.$refs.finishDialogCancel) {
                    this.$refs.finishDialogCancel.focus();
                }
            });
        },
        finishDialogOpen() {
            return this.finishDialogRow !== null;
        },
        closeFinishDialog() {
            if (!this.markingOrderFinished) {
                this.finishDialogRow = null;
            }
        },
        finishDialogOrderRef() {
            return this.finishDialogRow ? this.finishDialogRow.order_ref : '';
        },
        finishDialogCancelled() {
            return !!(this.finishDialogRow && this.finishDialogRow.cancelled);
        },
        finishDialogRecorded() {
            return !!(this.finishDialogRow && (this.finishDialogRow.has_sell || this.finishDialogRow.has_return));
        },
        finishDialogCancelledText() {
            return this.finishDialogCancelled() ? 'Ya, sudah batal' : 'Belum batal di Aria';
        },
        finishDialogRecordedText() {
            const row = this.finishDialogRow;
            if (!row || (!row.has_sell && !row.has_return)) {
                return 'Belum ada di Aria';
            }
            if (row.has_sell && row.has_return) {
                return 'Ya, SELL dan retur ada';
            }
            return row.has_sell ? 'Ya, SELL ada' : 'Ya, retur ada';
        },
        finishDialogCheckClass(met) {
            return met ? 'border-emerald-200 bg-emerald-50 text-emerald-900' : 'border-gray-200 bg-white text-gray-600';
        },
        // What the server will do with this order, worded by OmnichannelOrderFinishWarning.
        finishDialogText() {
            const state = this.finishDialogRow ? this.finishDialogRow.finish_warning : null;
            return this.finishWarningTexts[state] || this.finishWarningTexts.ok || { note: '', confirm: 'Tandai selesai', danger: false };
        },
        finishDialogNoteClass() {
            const state = this.finishDialogRow ? this.finishDialogRow.finish_warning : null;
            if (this.finishDialogText().danger) {
                return 'border-red-200 bg-red-50 text-red-900';
            }
            return state === 'ask' ? 'border-amber-200 bg-amber-50 text-amber-950' : 'border-emerald-200 bg-emerald-50 text-emerald-900';
        },
        finishDialogConfirmClass() {
            return this.finishDialogText().danger ? 'bg-red-600 hover:bg-red-700' : 'bg-blue-700 hover:bg-blue-800';
        },
        confirmFinishDialog() {
            const row = this.finishDialogRow;
            const form = this.$refs.markOrderFinishedForm;
            if (!row || !form || this.markingOrderFinished) {
                return;
            }
            this.selected = { [this.selectionKey(row)]: row };
            this.finishWithoutSell = false;
            this.appendAwbRowsToForm(form);
            if (row.finish_mode === 'without_sell') {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'without_sell';
                input.value = '1';
                input.setAttribute('data-awb-dynamic', '1');
                form.appendChild(input);
            }
            this.markingOrderFinished = true;
            // After the next paint, so that a ticked "Tutup tanpa SELL" of the toolbar is not sent along.
            this.$nextTick(() => form.submit());
        },
        rowActionBusy() {
            return this.awbRequesting || this.awbClearingReadyToShip || this.refreshingStatus || this.markingOrderFinished;
        },
        // One row's own button: sends that order alone through the same form as the toolbar button.
        runRowAction(action, channel, orderRef) {
            const row = this.rowFromPage(channel, orderRef);
            if (!row || this.rowActionBusy()) {
                return;
            }
            const actions = {
                handoff: {
                    form: this.$refs.awbClearReadyForm,
                    allowed: this.rowClearReadyToShipEligible(row),
                    question: 'Order ' + orderRef + ' sudah diserahkan ke kurir? SELL lalu diposting otomatis.',
                    busy: 'awbClearingReadyToShip',
                },
                request_awb: {
                    form: this.$refs.awbRequestForm,
                    allowed: this.rowAwbSelectable(row),
                    question: null,
                    busy: 'awbRequesting',
                },
                status: {
                    form: this.$refs.refreshStatusForm,
                    allowed: this.rowStatusCheckable(row),
                    question: null,
                    busy: 'refreshingStatus',
                },
            };
            const chosen = actions[action];
            if (!chosen || !chosen.form || !chosen.allowed) {
                return;
            }
            if (chosen.question !== null && !confirm(chosen.question)) {
                return;
            }
            this.selected = { [this.selectionKey(row)]: row };
            if (!this.appendAwbRowsToForm(chosen.form)) {
                return;
            }
            this.resetAwbToolbarBusy();
            this[chosen.busy] = true;
            chosen.form.submit();
        },
        // The strip under a row: what the row itself no longer shows. Nothing is loaded for it.
        toggleRowInfo(channel, orderRef) {
            const key = this.rowKey(channel, orderRef);
            if (this.openInfoKey === key) {
                this.openInfoKey = null;
                if (this.expandedKey === key) {
                    this.expandedKey = null;
                }
                return;
            }
            this.openInfoKey = key;
        },
        isRowInfoOpen(channel, orderRef) {
            return this.openInfoKey === this.rowKey(channel, orderRef);
        },
        openRowDetail(channel, orderRef, url) {
            const key = this.rowKey(channel, orderRef);
            this.openInfoKey = key;
            if (this.expandedKey !== key) {
                this.toggleDetail(channel, orderRef, url);
            }
        },
        async toggleDetail(channel, orderRef, url) {
            const key = this.rowKey(channel, orderRef);
            if (this.expandedKey === key) {
                this.expandedKey = null;
                return;
            }
            this.expandedKey = key;
            if (this.detailHtml[key]) {
                return;
            }
            this.loadingKey = key;
            try {
                const res = await fetch(url, {
                    headers: { 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
                });
                if (!res.ok) {
                    this.detailHtml[key] = '<p class=\'p-3 text-xs text-red-600\'>Gagal memuat detail.</p>';
                    return;
                }
                this.detailHtml[key] = await res.text();
            } catch (e) {
                this.detailHtml[key] = '<p class=\'p-3 text-xs text-red-600\'>Gagal memuat detail.</p>';
            } finally {
                this.loadingKey = null;
            }
        },
        isExpanded(channel, orderRef) {
            return this.expandedKey === this.rowKey(channel, orderRef);
        },
        isLoading(channel, orderRef) {
            return this.loadingKey === this.rowKey(channel, orderRef);
        },
        detailFor(channel, orderRef) {
            return this.detailHtml[this.rowKey(channel, orderRef)] ?? '';
        },
        toggleRow(id) {
            this.expandedId = this.expandedId === id ? null : id;
        },
        isRowExpanded(id) {
            return this.expandedId === id;
        },
    }));
});
</script>