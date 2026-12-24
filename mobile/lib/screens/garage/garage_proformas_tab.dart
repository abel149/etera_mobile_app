import 'package:flutter/material.dart';
import 'package:intl/intl.dart';
import 'package:provider/provider.dart';
import '../../config/theme.dart';
import '../../providers/auth_provider.dart';
import '../../services/garage_service.dart';
import '../../widgets/etera_card.dart';
import 'garage_inbox_detail_screen.dart';

class GarageProformasTab extends StatefulWidget {
  final ValueNotifier<int>? refreshTrigger;
  final VoidCallback? onChanged;
  const GarageProformasTab({super.key, this.refreshTrigger, this.onChanged});

  @override
  State<GarageProformasTab> createState() => _GarageProformasTabState();
}

class _GarageProformasTabState extends State<GarageProformasTab> {
  bool _loading = true;
  bool _loadingMore = false;
  String? _error;
  List<Map<String, dynamic>> _items = [];
  int _currentPage = 1;
  int _lastPage = 1;
  final _scrollController = ScrollController();

  @override
  void initState() {
    super.initState();
    widget.refreshTrigger?.addListener(_reload);
    _scrollController.addListener(_onScroll);
    _load();
  }

  @override
  void dispose() {
    widget.refreshTrigger?.removeListener(_reload);
    _scrollController.dispose();
    super.dispose();
  }

  void _reload() => _load();

  void _onScroll() {
    if (_scrollController.position.pixels >=
            _scrollController.position.maxScrollExtent - 200 &&
        !_loadingMore &&
        _currentPage < _lastPage) {
      _load(page: _currentPage + 1, append: true);
    }
  }

  Future<void> _load({int page = 1, bool append = false}) async {
    setState(() {
      if (append) {
        _loadingMore = true;
      } else {
        _loading = true;
        _error = null;
      }
    });

    final res = await GarageService.getProformas(page: page);
    if (!mounted) return;

    if (res['unauthorized'] == true) {
      context.read<AuthProvider>().logout();
      Navigator.pushNamedAndRemoveUntil(context, '/login', (r) => false);
      return;
    }

    if (res['success'] == true) {
      final raw = (res['data'] as List? ?? [])
          .map((e) => Map<String, dynamic>.from(e as Map))
          .toList();
      final pagination = res['pagination'] as Map? ?? {};
      setState(() {
        _loading = false;
        _loadingMore = false;
        _currentPage = (pagination['current_page'] as num?)?.toInt() ?? 1;
        _lastPage = (pagination['last_page'] as num?)?.toInt() ?? 1;
        _items = append ? [..._items, ...raw] : raw;
      });
    } else {
      setState(() {
        _loading = false;
        _loadingMore = false;
        _error = res['message']?.toString() ?? 'Failed to load proformas';
      });
    }
  }

  Future<void> _open(int id) async {
    final result = await Navigator.push(
      context,
      MaterialPageRoute(
          builder: (_) => GarageInboxDetailScreen(proformaId: id)),
    );
    if (result == true && widget.onChanged != null) {
      widget.onChanged!();
    } else {
      _load();
    }
  }

  @override
  Widget build(BuildContext context) {
    return RefreshIndicator(
      color: EteraTheme.green,
      onRefresh: _load,
      child: _loading
          ? const Center(
              child: CircularProgressIndicator(color: EteraTheme.green))
          : _error != null
              ? _message(Icons.error_outline, _error!, isError: true)
              : _items.isEmpty
                  ? _message(Icons.description_outlined,
                      'No proformas available\nPublished proformas open for garage bids appear here.')
                  : ListView.builder(
                      controller: _scrollController,
                      physics: const AlwaysScrollableScrollPhysics(),
                      padding: const EdgeInsets.fromLTRB(16, 12, 16, 32),
                      itemCount: _items.length + (_loadingMore ? 1 : 0),
                      itemBuilder: (_, i) {
                        if (i == _items.length) {
                          return const Center(
                            child: Padding(
                              padding: EdgeInsets.all(16),
                              child: CircularProgressIndicator(
                                  color: EteraTheme.green),
                            ),
                          );
                        }
                        final item = _items[i];
                        final id = (item['id'] as num?)?.toInt();
                        return _ProformaCard(
                          item: item,
                          onTap: id == null ? null : () => _open(id),
                        );
                      },
                    ),
    );
  }

  Widget _message(IconData icon, String msg, {bool isError = false}) {
    final color = isError ? EteraTheme.error : EteraTheme.textMuted;
    return ListView(
      physics: const AlwaysScrollableScrollPhysics(),
      children: [
        const SizedBox(height: 120),
        Center(
          child: Padding(
            padding: const EdgeInsets.symmetric(horizontal: 32),
            child: Column(mainAxisSize: MainAxisSize.min, children: [
              Icon(icon, size: 48, color: color),
              const SizedBox(height: 12),
              Text(msg,
                  style: TextStyle(color: color), textAlign: TextAlign.center),
              if (isError) ...[
                const SizedBox(height: 12),
                ElevatedButton(onPressed: _load, child: const Text('Retry')),
              ],
            ]),
          ),
        ),
      ],
    );
  }
}

class _ProformaCard extends StatelessWidget {
  final Map<String, dynamic> item;
  final VoidCallback? onTap;
  const _ProformaCard({required this.item, required this.onTap});

  @override
  Widget build(BuildContext context) {
    final brand = item['brand']?.toString() ?? '—';
    final model = item['model']?.toString() ?? '';
    final year = item['year']?.toString() ?? '';
    final fileNum = item['file_number']?.toString() ?? '';
    final customer = item['customer_name']?.toString() ?? '—';
    final partsCount = (item['parts_count'] as num?)?.toInt() ?? 0;
    final status = item['status']?.toString() ?? '';
    DateTime? dt;
    try {
      dt = DateTime.parse(item['created_at']?.toString() ?? '').toLocal();
    } catch (_) {}

    final statusColor = status == 'published'
        ? EteraTheme.green
        : status == 'opened'
            ? Colors.blue
            : Colors.orange;

    return Padding(
      padding: const EdgeInsets.only(bottom: 10),
      child: GestureDetector(
        onTap: onTap,
        child: EteraCard(
          child: Row(children: [
            Container(
              width: 42,
              height: 42,
              decoration: BoxDecoration(
                color: statusColor.withValues(alpha: 0.1),
                borderRadius: BorderRadius.circular(10),
              ),
              child: Icon(Icons.description_outlined,
                  size: 20, color: statusColor),
            ),
            const SizedBox(width: 12),
            Expanded(
              child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text('$brand $model $year'.trim(),
                        style: const TextStyle(
                            fontWeight: FontWeight.w600, fontSize: 14)),
                    Text(customer,
                        style: const TextStyle(
                            fontSize: 12, color: EteraTheme.textMuted)),
                    Text(
                      '$partsCount part${partsCount == 1 ? '' : 's'}'
                      '${dt != null ? ' • ${DateFormat('MMM d, y').format(dt)}' : ''}',
                      style: const TextStyle(
                          fontSize: 11, color: EteraTheme.textMuted),
                    ),
                  ]),
            ),
            Column(crossAxisAlignment: CrossAxisAlignment.end, children: [
              if (fileNum.isNotEmpty)
                Text('#$fileNum',
                    style: const TextStyle(
                        fontSize: 11, color: EteraTheme.textMuted)),
              const SizedBox(height: 4),
              const Icon(Icons.chevron_right,
                  color: EteraTheme.textMuted, size: 18),
            ]),
          ]),
        ),
      ),
    );
  }
}
