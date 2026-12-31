<script>
document.addEventListener('alpine:init', () => {
    Alpine.data('omnichannelOrdersPage', (config) => ({
        expandedKey: null,
        expandedId: null,
        detailHtml: {},
        loadingKey: null,
        warehouseById: config.warehouseById ?? {},
        warehouseLoadingIds: config.warehouseLoadingIds ?? [],
        warehouseLabelsUrl: config.warehouseLabelsUrl ?? '',
        warehouseLabelsFetchInFlight: false,
        pageRows: config.pageRows ?? [],
        canReprintAwb: config.canReprintAwb ?? false,
        canMarkFinished: config.canMarkFinished ?? false,
        isEventsView: config.isEventsView ?? false,
        awbPrinting: false,
        awbRequesting: false,
        awbMarkingReady: false,
        awbClearingReadyToShip: false,
        markingOrderFinished: false,
        awbRequestSafetyTimer: null,
        selected: {},
        init() {
            this.resetAwbToolbarBusy();
            window.addEventListener('pageshow', () => {
                this.resetAwbToolbarBusy();
            });
            this.hydrateWarehouseLabels();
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
        },
        rowAwbSelectable(row) {
            return this.canReprintAwb || !row.awb_printed;
        },
        rowCourierHandoffEligible(row) {
            return !!row.courier_handoff_eligible;
        },
        rowBulkSelectable(row) {
            return this.rowAwbSelectable(row) || this.rowCourierHandoffEligible(row);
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
        submitMarkOrderFinished(e) {
            e.preventDefault();
            const form = this.$refs.markOrderFinishedForm;
            if (!form || !this.appendAwbRowsToForm(form)) {
                return;
            }
            const rows = Object.values(this.selected);
            const notEligible = rows.filter((row) => !this.rowMarkFinishedEligible(row));
            if (notEligible.length > 0) {
                const ok = confirm(
                    notEligible.length + ' order tidak memenuhi syarat tandai selesai — akan dilewati. Lanjut?',
                );
                if (!ok) {
                    return;
                }
            }
            if (!confirm('Tandai terpilih selesai tanpa posting retur dan keluarkan dari antrian aktif?')) {
                return;
            }
            this.markingOrderFinished = true;
            form.submit();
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
        warehouseLabel(orderId) {
            const key = String(orderId);
            return this.warehouseById[key] ?? this.warehouseById[orderId] ?? null;
        },
        warehouseIdMatches(storedId, orderId) {
            return Number(storedId) === Number(orderId);
        },
        warehousePending(orderId) {
            return this.warehouseLoadingIds.some((id) => this.warehouseIdMatches(id, orderId));
        },
        clearWarehouseLoadingForIds(batchIds) {
            const requested = new Set(batchIds.map((id) => String(id)));
            this.warehouseLoadingIds = this.warehouseLoadingIds.filter((id) => !requested.has(String(id)));
        },
        warehouseAriaName(orderId) {
            const row = this.warehouseLabel(orderId);
            return row && row.aria_name ? row.aria_name : null;
        },
        warehouseUnmapped(orderId) {
            const row = this.warehouseLabel(orderId);
            return row ? !!row.unmapped : false;
        },
        async hydrateWarehouseLabels() {
            if (this.isEventsView || this.warehouseLoadingIds.length === 0 || !this.warehouseLabelsUrl) {
                return;
            }
            if (this.warehouseLabelsFetchInFlight) {
                return;
            }
            const ids = this.warehouseLoadingIds.slice();
            this.warehouseLabelsFetchInFlight = true;
            try {
                const res = await fetch(this.warehouseLabelsUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.getAttribute('content') ?? '',
                    },
                    body: JSON.stringify({ ids }),
                });
                if (!res.ok) {
                    return;
                }
                const data = await res.json();
                if (!data.labels || typeof data.labels !== 'object') {
                    return;
                }
                for (const [id, label] of Object.entries(data.labels)) {
                    this.warehouseById[String(id)] = label;
                }
                this.clearWarehouseLoadingForIds(ids);
            } catch (e) {
                /* keep spinners; maintainer can refresh */
            } finally {
                this.warehouseLabelsFetchInFlight = false;
            }
        },
    }));
});
</script>