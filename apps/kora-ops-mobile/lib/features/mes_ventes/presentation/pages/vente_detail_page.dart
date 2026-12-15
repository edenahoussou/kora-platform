import 'package:flutter/material.dart';

import '../../../../app/theme/app_spacing.dart';
import '../../../../core/widgets/screen_header.dart';
import '../../../../injection/injection.dart';
import '../../data/mes_ventes_repository.dart';
import '../../domain/entities/counter_sale.dart';
import '../widgets/vente_detail_view.dart';

/// Une vente de « Mes ventes » : le récapitulatif et ses billets.
class VenteDetailPage extends StatelessWidget {
  const VenteDetailPage({super.key, required this.sale});

  final CounterSale sale;

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: ScreenHeader(eyebrow: 'Mes ventes', title: sale.reference),
      body: SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(
            AppSpacing.md,
            0,
            AppSpacing.md,
            0,
          ),
          child: VenteDetailView(
            sale: sale,
            loadTickets: getIt<MesVentesRepository>().tickets,
          ),
        ),
      ),
    );
  }
}
