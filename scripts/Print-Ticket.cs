using System;
using System.Collections.Generic;
using System.Drawing;
using System.Drawing.Printing;

// Uses the installed Windows driver, not a brand-specific ESC/POS dialect.
public static class SithinemTicketPrinter
{
    // Plain text, every line in the normal style (tickets from an older site).
    public static void Print(string printer, int widthMm, string title, string text)
    {
        string[] texts = (text ?? string.Empty).Replace("\r", string.Empty).Split('\n');
        PrintLines(printer, widthMm, title, texts, new string[texts.Length]);
    }

    // One style per line: "large" (pickup time, order number), "bold" (dishes) or "normal".
    public static void PrintLines(string printer, int widthMm, string title, string[] texts, string[] styles)
    {
        if (texts == null || texts.Length == 0) texts = new[] { string.Empty };
        using (var document = new PrintDocument())
        using (var normal = new Font(FontFamily.GenericMonospace, 9, FontStyle.Regular))
        using (var bold = new Font(FontFamily.GenericMonospace, 10, FontStyle.Bold))
        using (var large = new Font(FontFamily.GenericMonospace, widthMm >= 80 ? 18 : 14, FontStyle.Bold))
        using (var format = new StringFormat(StringFormat.GenericDefault))
        {
            document.PrinterSettings.PrinterName = printer;
            if (!document.PrinterSettings.IsValid)
                throw new InvalidOperationException("Imprimante Windows introuvable : " + printer);
            document.PrinterSettings.Copies = 1;
            document.PrintController = new StandardPrintController();
            document.DocumentName = title;
            document.OriginAtMargins = true;
            document.DefaultPageSettings.Landscape = false;
            int width = (int)Math.Round(widthMm / 25.4 * 100);
            int margin = 16; // 4 mm on each side.
            document.DefaultPageSettings.Margins = new Margins(margin, margin, margin, margin);
            format.FormatFlags = StringFormatFlags.LineLimit;

            var fonts = new Font[texts.Length];
            for (int i = 0; i < texts.Length; i++)
            {
                string style = styles != null && i < styles.Length ? styles[i] : null;
                fonts[i] = style == "large" ? large : style == "bold" ? bold : normal;
                if (texts[i] == null) texts[i] = string.Empty;
            }

            Func<Graphics, float, float[]> measure = (graphics, lineWidth) =>
            {
                var heights = new float[texts.Length];
                for (int i = 0; i < texts.Length; i++)
                {
                    // An empty line still takes the height of a blank line.
                    string sample = texts[i].Length == 0 ? " " : texts[i];
                    heights[i] = (float)Math.Ceiling(graphics.MeasureString(sample, fonts[i], (int)lineWidth, format).Height);
                }
                return heights;
            };

            using (var graphics = document.PrinterSettings.CreateMeasurementGraphics())
            {
                graphics.PageUnit = GraphicsUnit.Display;
                float total = 0;
                foreach (float lineHeight in measure(graphics, width - margin * 2)) total += lineHeight;
                int height = Math.Max(200, (int)Math.Ceiling(total) + margin * 2 + 20);
                document.DefaultPageSettings.PaperSize = new PaperSize("Sithinem ticket", width, Math.Min(height, 32700));
            }

            int next = 0;
            document.PrintPage += (sender, args) =>
            {
                args.Graphics.PageUnit = GraphicsUnit.Display;
                float safeWidth = Math.Min(width - margin * 2, args.MarginBounds.Width);
                float safeHeight = args.MarginBounds.Height;
                if (safeWidth <= 0 || safeHeight <= 0)
                    throw new InvalidOperationException("Le format papier du pilote est incompatible avec le ticket.");
                float[] heights = measure(args.Graphics, safeWidth);
                float y = 0;
                int first = next;
                while (next < texts.Length && (next == first || y + heights[next] <= safeHeight))
                {
                    // A single line taller than the page is clipped rather than blocking the ticket.
                    float lineHeight = Math.Min(heights[next], safeHeight - y);
                    args.Graphics.DrawString(texts[next], fonts[next], Brushes.Black,
                        new RectangleF(0, y, safeWidth, lineHeight), format);
                    y += heights[next];
                    next++;
                }
                args.HasMorePages = next < texts.Length;
            };
            document.Print();
        }
    }
}
