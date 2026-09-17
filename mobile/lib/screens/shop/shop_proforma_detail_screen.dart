import 'package:flutter/material.dart';
import '../../config/theme.dart';
import '../../services/encryption_service.dart';
import '../../services/shop_service.dart';
import '../../utils/e2e_crypto.dart';
import '../../widgets/etera_card.dart';

class ShopProformaDetailScreen extends StatefulWidget {
  final int proformaId;
  const ShopProformaDetailScreen({super.key, required this.proformaId});

  @override
  State<ShopProformaDetailScreen> createState() => _ShopProformaDetailScreenState();
}

class _ShopProformaDetailScreenState extends State<ShopProformaDetailScreen> {
  bool _loading   = true;
  String? _error;
  Map<String, dynamic>? _proforma;
  List<Map<String, dynamic>> _parts = [];
  bool _alreadyApplied = false;
  bool _submitting     = false;

  // Partial state
  bool _isPartial = false;
  List<Map<String, dynamic>> _partialGroups = []; // [{inbox_group, parts_needed, locked_part_ids}]
  Set<int> _lockedPartIds = {};
  int? _assignedGroup; // group the shop will submit to (from partial invite)

  // Encryption state
  bool   _encryptionRequired = false;
  String _insurancePublicKey = '';

  final _formKey         = GlobalKey<FormState>();
  final _discountCtrl    = TextEditingController(text: '0');
  List<TextEditingController> _priceControllers = [];
  double _liveTotal = 0;

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _discountCtrl.dispose();
    for (final c in _priceControllers) { c.dispose(); }
    super.dispose();
  }

  Future<void> _load() async {
    setState(() { _loading = true; _error = null; });

    // Load proforma detail and public-key check in parallel
    final results = await Future.wait([
      ShopService.getProformaDetail(widget.proformaId),
      EncryptionService.getPublicKey(widget.proformaId),
    ]);

    final res    = results[0];
    final pkRes  = results[1];

    if (!mounted) return;

    // Handle encryption info
    if (pkRes['success'] == true) {
      setState(() {
        _encryptionRequired = pkRes['has_encryption'] == true;
        _insurancePublicKey = pkRes['public_key']?.toString() ?? '';
      });
    } else {
      setState(() => _encryptionRequired = false);
    }

    if (res['success'] == true && res['data'] is Map) {
      final data    = res['data'] as Map;
      final rawParts = (data['parts'] as List? ?? [])
          .map((e) => Map<String, dynamic>.from(e as Map))
          .toList();

      // Parse partial info from the top-level response fields
      final isPartial     = res['is_partial'] == true;
      final partialGroups = (res['partial_groups'] as List? ?? [])
          .map((e) => Map<String, dynamic>.from(e as Map))
          .toList();

      final lockedIds = <int>{};
      int? assignedGroup;
      for (final g in partialGroups) {
        final grp = (g['inbox_group'] as num?)?.toInt();
        final locked = (g['locked_part_ids'] as List? ?? []);
        for (final lid in locked) {
          lockedIds.add((lid as num).toInt());
        }
        // Use the first partial group as the assigned group for submission
        if (assignedGroup == null && grp != null) {
          assignedGroup = grp;
        }
      }

      for (final c in _priceControllers) { c.dispose(); }
      final controllers = rawParts.map((_) {
        final c = TextEditingController();
        c.addListener(_recalc);
        return c;
      }).toList();
      _discountCtrl.addListener(_recalc);

      setState(() {
        _loading          = false;
        _proforma         = Map<String, dynamic>.from(data['proforma'] as Map? ?? data);
        _parts            = rawParts;
        _priceControllers = controllers;
        _alreadyApplied   = data['already_applied'] == true || res['already_applied'] == true;
        _isPartial        = isPartial;
        _partialGroups    = partialGroups;
        _lockedPartIds    = lockedIds;
        _assignedGroup    = assignedGroup;
        _liveTotal        = 0;
      });
    } else {
      setState(() { _loading = false; _error = res['message']?.toString() ?? 'Failed to load'; });
    }
  }

  void _recalc() {
    double subtotal = 0;
    for (int i = 0; i < _parts.length; i++) {
      if (_lockedPartIds.contains(_parts[i]['id'])) continue; // locked parts don't count
      final qty       = ((_parts[i]['quantity'] as num?)?.toDouble() ?? 1);
      final unitPrice = double.tryParse(_priceControllers[i].text.trim()) ?? 0;
      subtotal += unitPrice * qty;
    }
    final discount = double.tryParse(_discountCtrl.text.trim()) ?? 0;
    final total    = subtotal - (subtotal * discount / 100);
    setState(() => _liveTotal = total < 0 ? 0 : total);
  }

  // Whether the form should be shown (either not applied, or applied but has
  // an active partial invite for remaining parts).
  bool get _showForm => !_alreadyApplied || _isPartial;

  // ── Plain submission ──────────────────────────────────────────────────────
  Future<void> _submitPlain() async {
    if (!_formKey.currentState!.validate()) return;

    final parts = <Map<String, dynamic>>[];
    for (int i = 0; i < _parts.length; i++) {
      if (_lockedPartIds.contains(_parts[i]['id'])) continue; // skip locked
      final unitPrice = double.tryParse(_priceControllers[i].text.trim()) ?? 0;
      if (unitPrice > 0) {
        parts.add({
          'proforma_part_id': _parts[i]['id'],
          'unit_price':       unitPrice,
        });
      }
    }
    if (parts.isEmpty) {
      _showSnack('Enter at least one part price.', error: true);
      return;
    }

    final body = <String, dynamic>{
      'discount': double.tryParse(_discountCtrl.text.trim()) ?? 0,
      'parts':    parts,
    };
    if (_isPartial && _assignedGroup != null) {
      body['application_mode'] = 'partial';
      body['assigned_group']   = _assignedGroup;
    }

    setState(() => _submitting = true);
    final res = await ShopService.applyProforma(widget.proformaId, body);
    if (!mounted) return;
    setState(() => _submitting = false);
    if (res['success'] == true) {
      setState(() {
        _alreadyApplied = true;
        _isPartial      = false; // partial invite consumed
      });
      _showSnack('Quote submitted successfully!');
    } else {
      _showSnack(res['message']?.toString() ?? 'Failed to submit', error: true);
    }
  }

  // ── Encrypted submission (per-part) ────────────────────────────────────────
  Future<void> _submitEncrypted() async {
    if (!_formKey.currentState!.validate()) return;
    if (_insurancePublicKey.isEmpty) {
      _showSnack('Could not load the insurance public key. Please refresh and try again.', error: true);
      return;
    }

    // Collect parts with a price entered (skip locked parts)
    final pricedParts = <Map<String, dynamic>>[];
    for (int i = 0; i < _parts.length; i++) {
      if (_lockedPartIds.contains(_parts[i]['id'])) continue;
      final unitPrice = double.tryParse(_priceControllers[i].text.trim()) ?? 0;
      if (unitPrice > 0) {
        pricedParts.add({
          'index':      i,
          'part_id':    _parts[i]['id'],
          'unit_price': unitPrice,
          'quantity':   ((_parts[i]['quantity'] as num?)?.toDouble() ?? 1),
        });
      }
    }

    if (pricedParts.isEmpty) {
      _showSnack('Enter prices for at least one part before submitting.', error: true);
      return;
    }

    setState(() => _submitting = true);
    try {
      // Encrypt each part's unit price individually with the insurance public key
      final encryptedParts = <Map<String, dynamic>>[];
      for (final pp in pricedParts) {
        final unitPrice = pp['unit_price'] as double;
        final quantity  = pp['quantity'] as double;
        final encUnit   = encryptAmount(unitPrice, _insurancePublicKey);
        final encTotal  = encryptAmount(unitPrice * quantity, _insurancePublicKey);
        encryptedParts.add({
          'proforma_part_id':     pp['part_id'],
          'encrypted_unit_price': encUnit.encryptedAmount,
          'encrypted_part_total': encTotal.encryptedAmount,
        });
      }

      final body = <String, dynamic>{
        'prices_encrypted': true,
        'discount':         double.tryParse(_discountCtrl.text.trim()) ?? 0,
        'parts':            encryptedParts,
      };
      if (_isPartial && _assignedGroup != null) {
        body['application_mode'] = 'partial';
        body['assigned_group']   = _assignedGroup;
      }

      final res = await ShopService.applyProforma(widget.proformaId, body);

      if (!mounted) return;
      setState(() => _submitting = false);
      if (res['success'] == true) {
        setState(() {
          _alreadyApplied = true;
          _isPartial      = false;
        });
        _showSnack('Encrypted quote submitted successfully!');
      } else {
        _showSnack(res['message']?.toString() ?? 'Submission failed.', error: true);
      }
    } catch (e) {
      if (!mounted) return;
      setState(() => _submitting = false);
      _showSnack('Encryption error: $e', error: true);
    }
  }

  void _showSnack(String msg, {bool error = false}) {
    ScaffoldMessenger.of(context).showSnackBar(SnackBar(
      content: Text(msg),
      backgroundColor: error ? EteraTheme.error : EteraTheme.green,
      behavior: SnackBarBehavior.floating,
    ));
  }

  @override
  Widget build(BuildContext context) {
    final p       = _proforma;
    String brand  = '';
    if (p != null) {
      final bd = p['brand'];
      brand = bd is Map ? (bd['name']?.toString() ?? '') : (bd?.toString() ?? '');
    }
    final fileNum = p?['file_number']?.toString() ?? '';
    final model   = p?['model']?.toString() ?? '';
    final year    = p?['year']?.toString() ?? '';

    return Scaffold(
      appBar: AppBar(
        title: Text(fileNum.isNotEmpty ? 'File #$fileNum' : 'Proforma Detail'),
        leading: IconButton(
          icon: const Icon(Icons.arrow_back_ios, size: 20),
          onPressed: () => Navigator.pop(context),
        ),
        actions: [
          IconButton(icon: const Icon(Icons.refresh), onPressed: _loading ? null : _load),
        ],
      ),
      body: _loading
          ? const Center(child: CircularProgressIndicator(color: EteraTheme.green))
          : _error != null
              ? Center(child: Column(mainAxisSize: MainAxisSize.min, children: [
                  const Icon(Icons.error_outline, size: 48, color: EteraTheme.error),
                  const SizedBox(height: 12),
                  Text(_error!, style: const TextStyle(color: EteraTheme.textMuted)),
                  const SizedBox(height: 16),
                  ElevatedButton(onPressed: _load, child: const Text('Retry')),
                ]))
              : SingleChildScrollView(
                  padding: const EdgeInsets.fromLTRB(16, 16, 16, 40),
                  child: Form(
                    key: _formKey,
                    child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [

                      // ── Vehicle info ──────────────────────────────────────
                      EteraCard(
                        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                          Row(children: [
                            Container(
                              width: 42, height: 42,
                              decoration: BoxDecoration(
                                color: EteraTheme.green.withValues(alpha: 0.1),
                                borderRadius: BorderRadius.circular(10),
                              ),
                              child: const Icon(Icons.directions_car_outlined, color: EteraTheme.green),
                            ),
                            const SizedBox(width: 12),
                            Expanded(child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                              Text('$brand $model $year',
                                  style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 16)),
                              Text('File #$fileNum',
                                  style: const TextStyle(fontSize: 12, color: EteraTheme.textMuted)),
                            ])),
                          ]),
                          const SizedBox(height: 10),
                          const Divider(height: 1),
                          const SizedBox(height: 10),
                          _InfoRow(label: 'Customer', value: p?['customer_name']?.toString()        ?? ''),
                          _InfoRow(label: 'Phone',    value: p?['customer_phone_number']?.toString() ?? ''),
                          _InfoRow(label: 'Plate',    value: p?['license_plate_number']?.toString()  ?? ''),
                          if ((p?['chassis_number']?.toString() ?? '').isNotEmpty)
                            _InfoRow(label: 'Chassis', value: p!['chassis_number'].toString()),
                          _InfoRow(label: 'Car Type', value: p?['car_type']?.toString() ?? ''),
                        ]),
                      ),
                      const SizedBox(height: 16),

                      // ── Encryption notice ─────────────────────────────────
                      if (_encryptionRequired)
                        Container(
                          margin: const EdgeInsets.only(bottom: 16),
                          padding: const EdgeInsets.all(14),
                          decoration: BoxDecoration(
                            color: Colors.orange.withValues(alpha: 0.08),
                            borderRadius: BorderRadius.circular(EteraTheme.radiusMd),
                            border: Border.all(color: Colors.orange.withValues(alpha: 0.3)),
                          ),
                          child: const Row(children: [
                            Icon(Icons.lock_outlined, color: Colors.orange, size: 18),
                            SizedBox(width: 10),
                            Expanded(child: Text(
                              'This insurance user has enabled E2E encryption. '
                              'Your price quote will be encrypted before submission — '
                              'only the insurance user can read the actual amount.',
                              style: TextStyle(fontSize: 13, color: Colors.orange, height: 1.4),
                            )),
                          ]),
                        ),

                      // ── Partial invite banner ────────────────────────────
                      if (_isPartial) ...[
                        Container(
                          padding: const EdgeInsets.all(14),
                          margin: const EdgeInsets.only(bottom: 16),
                          decoration: BoxDecoration(
                            color: Colors.orange.withValues(alpha: 0.08),
                            borderRadius: BorderRadius.circular(EteraTheme.radiusMd),
                            border: Border.all(color: Colors.orange.withValues(alpha: 0.3)),
                          ),
                          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                            const Row(children: [
                              Icon(Icons.layers_outlined, color: Colors.orange, size: 18),
                              SizedBox(width: 10),
                              Expanded(child: Text(
                                'Partial proforma invite',
                                style: TextStyle(fontWeight: FontWeight.w700, color: Colors.orange),
                              )),
                            ]),
                            const SizedBox(height: 8),
                            ..._partialGroups.map((g) {
                              final grp        = (g['inbox_group'] as num?)?.toInt();
                              final needed     = (g['parts_needed'] as num?)?.toInt() ?? 0;
                              final lockedCnt  = (g['locked_part_ids'] as List? ?? []).length;
                              return Padding(
                                padding: const EdgeInsets.only(top: 4),
                                child: Text(
                                  'Group $grp: $needed part${needed == 1 ? '' : 's'} needed • '
                                  '$lockedCnt already priced by another shop',
                                  style: const TextStyle(fontSize: 12, color: Colors.orange, height: 1.4),
                                ),
                              );
                            }),
                          ]),
                        ),
                      ],

                      // ── Already-applied banner (hidden when partial invite active) ─
                      if (_alreadyApplied && !_isPartial) ...[
                        Container(
                          padding: const EdgeInsets.all(16),
                          decoration: BoxDecoration(
                            color: EteraTheme.green.withValues(alpha: 0.08),
                            borderRadius: BorderRadius.circular(EteraTheme.radiusMd),
                            border: Border.all(color: EteraTheme.green.withValues(alpha: 0.3)),
                          ),
                          child: const Row(children: [
                            Icon(Icons.check_circle, color: EteraTheme.green),
                            SizedBox(width: 12),
                            Expanded(child: Text('You have already submitted a quote for this proforma.',
                                style: TextStyle(fontWeight: FontWeight.w600))),
                          ]),
                        ),
                        const SizedBox(height: 16),
                      ],

                      // ── Parts + price inputs ──────────────────────────────
                      if (_parts.isNotEmpty && _showForm) ...[
                        Row(children: [
                          Text('Parts Required (${_parts.length})',
                              style: Theme.of(context).textTheme.titleMedium
                                  ?.copyWith(fontWeight: FontWeight.w700)),
                          const Spacer(),
                          Text(
                            _encryptionRequired
                                ? 'Total will be encrypted'
                                : 'Enter unit price per part',
                            style: TextStyle(fontSize: 11, color: EteraTheme.green.withValues(alpha: 0.8)),
                          ),
                        ]),
                        const SizedBox(height: 10),
                        ...List.generate(_parts.length, (i) {
                          final part      = _parts[i];
                          final partId    = (part['id'] as num?)?.toInt();
                          final qty       = (part['quantity'] as num?)?.toInt() ?? 1;
                          final name      = part['name']?.toString()      ?? '';
                          final number    = part['number']?.toString()    ?? '';
                          final grade     = part['grade']?.toString()     ?? '';
                          final condition = part['condition']?.toString() ?? '';
                          final component = part['component']?.toString() ?? '';
                          final label     = name.isNotEmpty ? name : (component.isNotEmpty ? component : number);
                          final isLocked  = partId != null && _lockedPartIds.contains(partId);

                          return EteraCard(
                            margin: const EdgeInsets.only(bottom: 10),
                            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                              Row(children: [
                                Container(
                                  width: 30, height: 30,
                                  decoration: BoxDecoration(
                                    color: isLocked
                                        ? Colors.grey.withValues(alpha: 0.15)
                                        : EteraTheme.green.withValues(alpha: 0.1),
                                    borderRadius: BorderRadius.circular(7),
                                  ),
                                  child: Center(
                                    child: Text('${i + 1}',
                                        style: TextStyle(fontSize: 12, fontWeight: FontWeight.w700,
                                            color: isLocked ? Colors.grey : EteraTheme.green)),
                                  ),
                                ),
                                const SizedBox(width: 10),
                                Expanded(child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                                  Text(label.isNotEmpty ? label : 'Part #${i + 1}',
                                      style: TextStyle(fontWeight: FontWeight.w700, fontSize: 14,
                                          color: isLocked ? EteraTheme.textMuted : null)),
                                  Wrap(spacing: 8, children: [
                                    if (number.isNotEmpty) _Chip('# $number'),
                                    if (grade.isNotEmpty)  _Chip(grade),
                                    if (condition.isNotEmpty) _Chip(condition),
                                    _Chip('Qty: $qty'),
                                  ]),
                                ])),
                                if (isLocked)
                                  const Padding(
                                    padding: EdgeInsets.only(left: 8),
                                    child: Icon(Icons.lock, size: 16, color: Colors.grey),
                                  ),
                              ]),
                              if (isLocked) ...[
                                const SizedBox(height: 10),
                                Container(
                                  padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
                                  decoration: BoxDecoration(
                                    color: Colors.grey.withValues(alpha: 0.08),
                                    borderRadius: BorderRadius.circular(8),
                                  ),
                                  child: const Row(children: [
                                    Icon(Icons.check_circle_outline, size: 14, color: Colors.grey),
                                    SizedBox(width: 8),
                                    Expanded(child: Text(
                                      'Priced by another shop — no input needed.',
                                      style: TextStyle(fontSize: 12, color: Colors.grey),
                                    )),
                                  ]),
                                ),
                              ] else ...[
                                // Always show price field (used for total calc before encrypting)
                                const SizedBox(height: 10),
                                TextFormField(
                                  controller: _priceControllers[i],
                                  keyboardType: const TextInputType.numberWithOptions(decimal: true),
                                  decoration: InputDecoration(
                                    labelText: 'Unit Price (Br) × $qty',
                                    hintText: '0.00',
                                    prefixIcon: const Icon(Icons.attach_money, size: 18),
                                    suffixText: qty > 1
                                        ? '= ${((double.tryParse(_priceControllers[i].text.trim()) ?? 0) * qty).toStringAsFixed(0)} Br'
                                        : null,
                                    isDense: true,
                                  ),
                                  validator: (v) {
                                    if (v == null || v.trim().isEmpty) return null;
                                    if (double.tryParse(v.trim()) == null) return 'Invalid number';
                                    return null;
                                  },
                                ),
                              ],
                            ]),
                          );
                        }),
                      ],

                      // ── Discount + total ──────────────────────────────────
                      if (_showForm) ...[
                        const SizedBox(height: 6),
                        EteraCard(
                          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                            const Text('Discount & Total',
                                style: TextStyle(fontWeight: FontWeight.w700, fontSize: 14)),
                            const SizedBox(height: 10),
                            TextFormField(
                              controller: _discountCtrl,
                              keyboardType: const TextInputType.numberWithOptions(decimal: true),
                              decoration: const InputDecoration(
                                labelText: 'Discount %',
                                hintText: '0',
                                prefixIcon: Icon(Icons.percent, size: 18),
                                isDense: true,
                              ),
                              validator: (v) {
                                if (v == null || v.trim().isEmpty) return null;
                                final d = double.tryParse(v.trim());
                                if (d == null || d < 0 || d > 100) return '0–100 only';
                                return null;
                              },
                            ),
                            const SizedBox(height: 14),
                            Container(
                              padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
                              decoration: BoxDecoration(
                                gradient: EteraTheme.primaryGradient,
                                borderRadius: BorderRadius.circular(10),
                              ),
                              child: Row(children: [
                                Text(
                                  _encryptionRequired ? 'Total (will be encrypted):' : 'Total Quote:',
                                  style: const TextStyle(color: Colors.white, fontSize: 13),
                                ),
                                const Spacer(),
                                Row(children: [
                                  if (_encryptionRequired)
                                    const Padding(
                                      padding: EdgeInsets.only(right: 6),
                                      child: Icon(Icons.lock_outlined, color: Colors.white70, size: 14),
                                    ),
                                  Text('${_liveTotal.toStringAsFixed(2)} Br',
                                      style: const TextStyle(
                                          color: Colors.white, fontSize: 18, fontWeight: FontWeight.w800)),
                                ]),
                              ]),
                            ),
                          ]),
                        ),
                        const SizedBox(height: 20),

                        // ── Submit button ────────────────────────────────────
                        SizedBox(
                          width: double.infinity,
                          child: ElevatedButton.icon(
                            onPressed: _submitting
                                ? null
                                : _encryptionRequired
                                    ? _submitEncrypted
                                    : _submitPlain,
                            icon: _submitting
                                ? const SizedBox(width: 18, height: 18,
                                    child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
                                : Icon(_encryptionRequired ? Icons.lock_outlined : Icons.send_outlined),
                            label: Text(
                              _submitting
                                  ? 'Submitting…'
                                  : _isPartial
                                      ? (_encryptionRequired
                                          ? 'Submit Encrypted Partial Quote'
                                          : 'Submit Partial Quote')
                                      : (_encryptionRequired
                                          ? 'Submit Encrypted Quote'
                                          : 'Submit Quote'),
                              style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 16),
                            ),
                            style: ElevatedButton.styleFrom(
                              backgroundColor: _isPartial ? Colors.orange : EteraTheme.green,
                              foregroundColor: Colors.white,
                              padding: const EdgeInsets.symmetric(vertical: 15),
                            ),
                          ),
                        ),
                      ],

                      // ── Parts list (read-only when already applied, no partial) ─
                      if (_parts.isNotEmpty && !_showForm) ...[
                        Text('Parts (${_parts.length})',
                            style: Theme.of(context).textTheme.titleMedium
                                ?.copyWith(fontWeight: FontWeight.w700)),
                        const SizedBox(height: 10),
                        ...List.generate(_parts.length, (i) {
                          final part    = _parts[i];
                          final name    = part['name']?.toString()      ?? '';
                          final number  = part['number']?.toString()    ?? '';
                          final grade   = part['grade']?.toString()     ?? '';
                          final qty     = (part['quantity'] as num?)?.toInt() ?? 1;
                          final label   = name.isNotEmpty ? name : number;
                          return EteraCard(
                            margin: const EdgeInsets.only(bottom: 8),
                            child: Row(children: [
                              const Icon(Icons.build_outlined, size: 18, color: EteraTheme.green),
                              const SizedBox(width: 10),
                              Expanded(child: Text(
                                '${label.isNotEmpty ? label : 'Part #${i + 1}'} • $grade • Qty: $qty',
                                style: const TextStyle(fontSize: 13),
                              )),
                            ]),
                          );
                        }),
                      ],
                    ]),
                  ),
                ),
    );
  }
}

// ─── Helpers ──────────────────────────────────────────────────────────────────
class _InfoRow extends StatelessWidget {
  final String label, value;
  const _InfoRow({required this.label, required this.value});

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.only(top: 5),
    child: Row(children: [
      SizedBox(width: 75, child: Text('$label:', style: const TextStyle(fontSize: 12, color: EteraTheme.textMuted))),
      Expanded(child: Text(value, style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w600))),
    ]),
  );
}

class _Chip extends StatelessWidget {
  final String text;
  const _Chip(this.text);

  @override
  Widget build(BuildContext context) => Container(
    margin: const EdgeInsets.only(top: 3),
    padding: const EdgeInsets.symmetric(horizontal: 7, vertical: 2),
    decoration: BoxDecoration(
      color: EteraTheme.bgLight,
      borderRadius: BorderRadius.circular(6),
    ),
    child: Text(text, style: const TextStyle(fontSize: 11, color: EteraTheme.textSoft)),
  );
}
