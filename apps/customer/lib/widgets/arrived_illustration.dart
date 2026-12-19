import 'dart:math' as math;

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

/// The picture at the top of "Your order has arrived" (design benchmark,
/// Dec 2026, as HungerStation's bag and cup): a TastyLife paper bag and a
/// drink on a warm band, with a little confetti. Drawn in code, so it costs
/// no download and follows light and dark; a designer's artwork can replace
/// it later without touching the screen.
class ArrivedIllustration extends StatelessWidget {
  const ArrivedIllustration({super.key, this.height = 150});

  final double height;

  @override
  Widget build(BuildContext context) {
    final dark = Theme.of(context).brightness == Brightness.dark;
    return ExcludeSemantics(
      child: SizedBox(
        key: const Key('arrived-illustration'),
        height: height,
        width: double.infinity,
        child: CustomPaint(painter: _ArrivedPainter(dark: dark)),
      ),
    );
  }
}

class _ArrivedPainter extends CustomPainter {
  _ArrivedPainter({required this.dark});

  final bool dark;

  @override
  void paint(Canvas canvas, Size size) {
    final band = dark ? const Color(0xFF3A2A17) : const Color(0xFFFFF1E0);
    final arch = dark ? const Color(0xFF4A3520) : const Color(0xFFFFE2BF);
    final bag = dark ? const Color(0xFFB08A5A) : const Color(0xFFC9A26B);
    final bagShade = dark ? const Color(0xFF8E6C43) : const Color(0xFFAE8650);
    final ink = dark ? const Color(0xFF2A1A08) : const Color(0xFF4A2E10);

    final rect = Offset.zero & size;
    canvas.drawRRect(RRect.fromRectAndRadius(rect, const Radius.circular(20)), Paint()..color = band);

    final cx = size.width / 2;
    final ground = size.height * 0.86;
    final h = size.height;

    // A soft arch behind the scene.
    canvas.drawRRect(
      RRect.fromRectAndCorners(
        Rect.fromCenter(center: Offset(cx, h * 0.55), width: h * 1.25, height: h * 0.9),
        topLeft: Radius.circular(h * 0.62),
        topRight: Radius.circular(h * 0.62),
      ),
      Paint()..color = arch,
    );
    // Shadow on the ground.
    canvas.drawOval(Rect.fromCenter(center: Offset(cx + h * 0.05, ground), width: h * 1.2, height: h * 0.12), Paint()..color = arch);

    // The bag.
    final bw = h * 0.5;
    final bh = h * 0.56;
    final bagRect = Rect.fromLTWH(cx - bw * 0.25, ground - bh, bw, bh);
    final bagPath = Path()
      ..moveTo(bagRect.left + bw * 0.04, bagRect.top)
      ..lineTo(bagRect.right - bw * 0.04, bagRect.top)
      ..lineTo(bagRect.right, bagRect.bottom)
      ..lineTo(bagRect.left, bagRect.bottom)
      ..close();
    canvas.drawPath(bagPath, Paint()..color = bag);
    canvas.drawRect(Rect.fromLTWH(bagRect.left + bw * 0.04, bagRect.top, bw * 0.92, bh * 0.12), Paint()..color = bagShade);
    canvas.drawPath(bagPath, Paint()..color = ink..style = PaintingStyle.stroke..strokeWidth = 2.2..strokeJoin = StrokeJoin.round);
    // The label on the bag.
    final label = RRect.fromRectAndRadius(
      Rect.fromCenter(center: Offset(bagRect.center.dx, bagRect.top + bh * 0.56), width: bw * 0.7, height: bh * 0.3),
      const Radius.circular(6),
    );
    canvas.drawRRect(label, Paint()..color = ink);
    final words = TextPainter(
      text: TextSpan(
        text: 'TASTY\nLIFE',
        style: TextStyle(color: TastyColors.primary, fontSize: bh * 0.1, fontWeight: FontWeight.w900, height: 1.0),
      ),
      textAlign: TextAlign.center,
      textDirection: TextDirection.ltr,
    )..layout(maxWidth: bw * 0.7);
    words.paint(canvas, Offset(label.center.dx - words.width / 2, label.center.dy - words.height / 2));

    // The cup, in front and to the left.
    final cw = h * 0.24;
    final ch = h * 0.34;
    final cup = Rect.fromLTWH(cx - bw * 0.25 - cw * 0.75, ground - ch, cw, ch);
    final cupPath = Path()
      ..moveTo(cup.left, cup.top + ch * 0.12)
      ..lineTo(cup.right, cup.top + ch * 0.12)
      ..lineTo(cup.right - cw * 0.1, cup.bottom)
      ..lineTo(cup.left + cw * 0.1, cup.bottom)
      ..close();
    canvas.drawPath(cupPath, Paint()..color = dark ? const Color(0xFFEDE6DD) : Colors.white);
    canvas.drawRect(Rect.fromLTWH(cup.left + cw * 0.05, cup.top + ch * 0.42, cw * 0.9, ch * 0.3), Paint()..color = TastyColors.primary);
    canvas.drawPath(cupPath, Paint()..color = ink..style = PaintingStyle.stroke..strokeWidth = 2.2..strokeJoin = StrokeJoin.round);
    canvas.drawRRect(
      RRect.fromRectAndRadius(Rect.fromLTWH(cup.left - cw * 0.08, cup.top, cw * 1.16, ch * 0.14), const Radius.circular(4)),
      Paint()..color = ink,
    );

    // Confetti.
    final random = math.Random(7);
    const colours = [Color(0xFFE0457B), Color(0xFF3D9BE9), TastyColors.primary, Color(0xFF2EAD6B)];
    for (var i = 0; i < 9; i++) {
      final x = cx + (random.nextDouble() - 0.5) * h * 1.6;
      final y = h * (0.12 + random.nextDouble() * 0.32);
      final paint = Paint()..color = colours[i % colours.length];
      if (i.isEven) {
        canvas.drawCircle(Offset(x, y), h * 0.022, paint);
      } else {
        canvas.save();
        canvas.translate(x, y);
        canvas.rotate(random.nextDouble() * math.pi);
        canvas.drawRRect(RRect.fromRectAndRadius(Rect.fromCenter(center: Offset.zero, width: h * 0.07, height: h * 0.025), const Radius.circular(2)), paint);
        canvas.restore();
      }
    }
  }

  @override
  bool shouldRepaint(covariant _ArrivedPainter old) => old.dark != dark;
}
