import 'package:flutter/material.dart';

import '../api/aria_api.dart';
import 'scanner_screen.dart';

class OmnichannelAwbScanScreen extends StatefulWidget {
  const OmnichannelAwbScanScreen({super.key, required this.api});

  final AriaApi api;

  @override
  State<OmnichannelAwbScanScreen> createState() => _OmnichannelAwbScanScreenState();
}

class _OmnichannelAwbScanScreenState extends State<OmnichannelAwbScanScreen> {
  Map<String, dynamic>? _options;
  String? _error;
  bool _loading = true;
  bool _submitting = false;

  int? _warehouseId;
  bool _rememberDefaults = true;

  final List<String> _barcodes = [];

  @override
  void initState() {
    super.initState();
    _loadOptions();
  }

  Future<void> _loadOptions() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final j = await widget.api.getOmnichannelAwbScanOptions();
      if (!mounted) return;

      final defaults = j['defaults'];
      int? wh;
      if (defaults is Map) {
        final rawWh = defaults['warehouse_id'];
        if (rawWh is int) {
          wh = rawWh;
        } else if (rawWh != null) {
          wh = int.tryParse(rawWh.toString());
        }
      }

      setState(() {
        _options = j;
        _warehouseId = wh;
        _loading = false;
      });
    } catch (e) {
      if (!mounted) return;
      setState(() {
        _error = e.toString();
        _loading = false;
      });
    }
  }

  List<Map<String, dynamic>> _warehouses() {
    final list = _options?['warehouses'];
    if (list is List) {
      return list
          .whereType<Map>()
          .map((e) => Map<String, dynamic>.from(e))
          .toList();
    }
    return [];
  }

  String? _channelsHelperText() {
    final list = _options?['channels'];
    if (list is! List || list.isEmpty) return null;
    final labels = <String>[];
    for (final row in list) {
      if (row is Map) {
        final label = row['label']?.toString().trim();
        if (label != null && label.isNotEmpty) {
          labels.add(label);
        }
      }
    }
    if (labels.isEmpty) return null;
    return 'Channel native: ${labels.join(', ')}';
  }

  static String _skipLabel(Map<dynamic, dynamic> s) {
    final barcode = s['barcode']?.toString();
    if (barcode != null && barcode.isNotEmpty) return barcode;
    final orderRef = s['order_ref']?.toString();
    if (orderRef != null && orderRef.isNotEmpty) return orderRef;
    return s['raw']?.toString() ?? '?';
  }

  Future<void> _scan() async {
    final code = await Navigator.push<String>(
      context,
      MaterialPageRoute(builder: (c) => const ScannerScreen()),
    );
    if (code == null || code.trim().isEmpty) return;
    final trimmed = code.trim();
    if (_barcodes.contains(trimmed)) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(content: Text('Barcode already in list')),
        );
      }
      return;
    }
    setState(() => _barcodes.add(trimmed));
  }

  Future<void> _submit() async {
    if (_warehouseId == null) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Pick warehouse')),
      );
      return;
    }
    if (_barcodes.isEmpty) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Scan at least one AWB or order ref')),
      );
      return;
    }

    setState(() => _submitting = true);
    try {
      final result = await widget.api.submitOmnichannelAwbScan(
        warehouseId: _warehouseId!,
        barcodes: List<String>.from(_barcodes),
        rememberDefaults: _rememberDefaults,
      );
      if (!mounted) return;

      final created = result['created'];
      final updated = result['updated'];
      final skipped = result['skipped'];
      final createdN = created is List ? created.length : 0;
      final updatedN = updated is List ? updated.length : 0;
      final skippedN = skipped is List ? skipped.length : 0;
      final processedN = createdN + updatedN;

      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text(result['message']?.toString() ?? 'Submitted')),
      );

      if (skippedN == 0 && processedN > 0) {
        setState(() => _barcodes.clear());
      } else if (skippedN > 0 && processedN > 0 && skipped is List) {
        final skippedRaws = skipped
            .whereType<Map>()
            .map((s) => s['raw']?.toString())
            .whereType<String>()
            .toSet();
        setState(() {
          _barcodes.removeWhere((b) => !skippedRaws.contains(b));
        });
      }

      if (skippedN > 0 && skipped is List) {
        final details = skipped
            .whereType<Map>()
            .map((s) => '${_skipLabel(s)}: ${s['reason']}')
            .take(3)
            .join('\n');
        if (details.isNotEmpty && mounted) {
          await showDialog<void>(
            context: context,
            builder: (c) => AlertDialog(
              title: const Text('Skipped'),
              content: Text(details),
              actions: [
                TextButton(onPressed: () => Navigator.pop(c), child: const Text('OK')),
              ],
            ),
          );
        }
      }
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(e.toString())));
      }
    } finally {
      if (mounted) {
        setState(() => _submitting = false);
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final channelHint = _channelsHelperText();

    return Scaffold(
      appBar: AppBar(title: const Text('Scan AWB Omnichannel')),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : _error != null
              ? Center(child: Text(_error!))
              : Column(
                  children: [
                    Padding(
                      padding: const EdgeInsets.all(16),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.stretch,
                        children: [
                          DropdownButtonFormField<int>(
                            key: ValueKey('wh-$_warehouseId'),
                            initialValue: _warehouseId,
                            decoration: const InputDecoration(
                              labelText: 'Warehouse',
                              border: OutlineInputBorder(),
                            ),
                            items: _warehouses()
                                .map(
                                  (w) => DropdownMenuItem<int>(
                                    value: int.parse(w['id'].toString()),
                                    child: Text(w['name']?.toString() ?? 'Warehouse'),
                                  ),
                                )
                                .toList(),
                            onChanged: (v) => setState(() => _warehouseId = v),
                          ),
                          if (channelHint != null) ...[
                            const SizedBox(height: 8),
                            Text(
                              channelHint,
                              style: const TextStyle(fontSize: 12, color: Colors.black54),
                            ),
                          ],
                          const Padding(
                            padding: EdgeInsets.only(top: 8),
                            child: Text(
                              'Scan nomor resi (tracking) atau order_ref (SP-/TT-/TP- OK). '
                              'Hanya pesanan marketplace native, bukan antrean Jubelio.',
                              style: TextStyle(fontSize: 13, color: Colors.black54),
                            ),
                          ),
                          const SizedBox(height: 8),
                          SwitchListTile(
                            contentPadding: EdgeInsets.zero,
                            title: const Text('Remember warehouse'),
                            value: _rememberDefaults,
                            onChanged: (v) => setState(() => _rememberDefaults = v),
                          ),
                        ],
                      ),
                    ),
                    Expanded(
                      child: _barcodes.isEmpty
                          ? const Center(child: Text('No scans yet — tap Scan'))
                          : ListView.builder(
                              itemCount: _barcodes.length,
                              itemBuilder: (c, i) {
                                return ListTile(
                                  title: Text(_barcodes[i]),
                                  trailing: IconButton(
                                    icon: const Icon(Icons.delete_outline),
                                    onPressed: () => setState(() => _barcodes.removeAt(i)),
                                  ),
                                );
                              },
                            ),
                    ),
                    Padding(
                      padding: const EdgeInsets.all(16),
                      child: Row(
                        children: [
                          Expanded(
                            child: OutlinedButton.icon(
                              onPressed: _submitting ? null : _scan,
                              icon: const Icon(Icons.qr_code_scanner),
                              label: const Text('Scan'),
                            ),
                          ),
                          const SizedBox(width: 12),
                          Expanded(
                            child: FilledButton(
                              onPressed: _submitting ? null : _submit,
                              child: _submitting
                                  ? const SizedBox(
                                      width: 20,
                                      height: 20,
                                      child: CircularProgressIndicator(strokeWidth: 2),
                                    )
                                  : const Text('Submit to Aria'),
                            ),
                          ),
                        ],
                      ),
                    ),
                  ],
                ),
    );
  }
}