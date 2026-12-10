import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../../../core/widgets/traveller_form.dart';
import '../../domain/entities/guichet_traveller.dart';
import '../cubit/guichet_sale_cubit.dart';

/// Saisie de l'identité des voyageurs du guichet — simple habillage du
/// [TravellerForm] partagé (identique à l'app passager), branché sur le
/// [GuichetSaleCubit]. Un voyageur par siège choisi.
class GuichetVoyageursView extends StatelessWidget {
  const GuichetVoyageursView({super.key});

  @override
  Widget build(BuildContext context) {
    final GuichetSaleCubit cubit = context.read<GuichetSaleCubit>();
    final GuichetSaleState state = context.watch<GuichetSaleCubit>().state;

    final List<String> seatLabels = state.selectedSeatCodes.toList();
    final bool international = state.departure?.isInternational ?? false;

    return TravellerForm(
      seatLabels: seatLabels,
      international: international,
      errorMessage: state.errorMessage,
      onBack: cubit.back,
      onSubmit: (List<TravellerEntry> entries) {
        cubit.submitTravellers(
          entries.map(_toGuichetTraveller).toList(),
        );
      },
    );
  }

  static GuichetTraveller _toGuichetTraveller(TravellerEntry e) {
    return GuichetTraveller(
      firstName: e.firstName,
      lastName: e.lastName,
      phone: e.phone,
      seatCode: e.seatCode,
      email: e.email,
      documentType: switch (e.docType) {
        TravellerDocType.nationalId => TravelDocumentType.nationalId,
        TravellerDocType.biometricCard => TravelDocumentType.biometricCard,
        TravellerDocType.passport => TravelDocumentType.passport,
        TravellerDocType.consularCard => TravelDocumentType.consularCard,
        null => null,
      },
      documentNumber: e.documentNumber,
      nationality: e.nationalityCode,
      birthDate: e.birthDate,
      yellowFeverVaccinated: e.yellowFeverVaccinated,
    );
  }
}
