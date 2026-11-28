using System;
using System.Drawing;
using System.Drawing.Printing;
using System.Text.RegularExpressions;

// Uses the installed Windows driver, not a brand-specific ESC/POS dialect.
public static class SithinemTicketPrinter
{
    // Plain text, every line in the normal style (tickets from an older site).
    public static void Print(string printer, int widthMm, string title, string text)
    {
        string[] texts = (text ?? string.Empty).Replace("\r", string.Empty).Split('\n');
        PrintLines(printer, widthMm, title, texts, new string[texts.Length]);
    }

    // One style per line, chosen by the site: "title" (large, centred), "center" (bold, centred), "large",
    // "bold", "normal", "item" ("2 x Name": quantity column + bold name), "sub" (indented under the dish)
    // and "rule" (separator line). "item-box" and "sub-box" add a box to tick before the dish or side.
    // Unknown styles print as "normal".
    public static void PrintLines(string printer, int widthMm, string title, string[] texts, string[] styles)
    {
        if (texts == null || texts.Length == 0) texts = new[] { string.Empty };
        bool narrow = widthMm < 80;
        using (var document = new PrintDocument())
        using (var normal = new Font(FontFamily.GenericMonospace, 9, FontStyle.Regular))
        using (var bold = new Font(FontFamily.GenericMonospace, 10, FontStyle.Bold))
        using (var large = new Font(FontFamily.GenericMonospace, narrow ? 14 : 18, FontStyle.Bold))
        using (var item = new Font(FontFamily.GenericMonospace, narrow ? 10 : 12, FontStyle.Bold))
        using (var sub = new Font(FontFamily.GenericMonospace, 9, FontStyle.Bold))
        using (var left = new StringFormat(StringFormat.GenericDefault))
        using (var center = new StringFormat(StringFormat.GenericDefault))
        using (var pen = new Pen(Color.Black, 2))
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
            left.FormatFlags = StringFormatFlags.LineLimit;
            center.FormatFlags = StringFormatFlags.LineLimit;
            center.Alignment = StringAlignment.Center;

            int count = texts.Length;
            var kinds = new string[count];
            var fonts = new Font[count];
            var quantities = new string[count];
            var bodies = new string[count];
            var boxed = new bool[count];
            bool anyBox = false;
            var itemPattern = new Regex(@"^(\d+) x (.*)$");
            for (int i = 0; i < count; i++)
            {
                string text = texts[i] ?? string.Empty;
                string style = styles != null && i < styles.Length && styles[i] != null ? styles[i] : "normal";
                if (style.EndsWith("-box"))
                {
                    boxed[i] = anyBox = true;
                    style = style.Substring(0, style.Length - 4);
                    if (text.StartsWith("[ ] ")) text = text.Substring(4);
                }
                bodies[i] = text;
                quantities[i] = null;
                switch (style)
                {
                    case "title": fonts[i] = large; break;
                    case "large": fonts[i] = large; break;
                    case "center": fonts[i] = bold; break;
                    case "bold": fonts[i] = bold; break;
                    case "sub": fonts[i] = sub; break;
                    case "rule": fonts[i] = normal; break;
                    case "item":
                        fonts[i] = item;
                        Match match = itemPattern.Match(text);
                        if (match.Success)
                        {
                            quantities[i] = match.Groups[1].Value + "x";
                            bodies[i] = match.Groups[2].Value;
                        }
                        break;
                    default: style = "normal"; fonts[i] = normal; break;
                }
                kinds[i] = style;
            }

            // Width of the quantity column ("99x "), shared by dish names and their details.
            Func<Graphics, float> indentOf = graphics => (float)Math.Ceiling(graphics.MeasureString("99x ", item).Width);
            // Side of the box to tick, and the room it takes before the text.
            Func<Graphics, Font, float> boxSide = (graphics, font) => (float)Math.Floor(graphics.MeasureString("X", font).Height * 0.7f);
            Func<Graphics, Font, float> boxRoom = (graphics, font) => boxSide(graphics, font) + 8;
            // Where the dish text starts, after the boxes of the room copy (same for dishes and their sides).
            Func<Graphics, int, float> startOf = (graphics, i) =>
            {
                float start = anyBox ? boxRoom(graphics, item) : 0;
                if (kinds[i] == "sub") start += indentOf(graphics);
                if (kinds[i] == "sub" && boxed[i]) start += boxRoom(graphics, fonts[i]);
                return start;
            };

            Func<Graphics, float, float[]> measure = (graphics, lineWidth) =>
            {
                float indent = indentOf(graphics);
                var heights = new float[count];
                for (int i = 0; i < count; i++)
                {
                    // An empty line still takes the height of a blank line.
                    string sample = bodies[i].Length == 0 ? " " : bodies[i];
                    if (kinds[i] == "rule")
                        heights[i] = 14;
                    else if (kinds[i] == "item" || kinds[i] == "sub")
                    {
                        float textStart = startOf(graphics, i) + (kinds[i] == "item" ? indent : 0);
                        heights[i] = (float)Math.Ceiling(graphics.MeasureString(sample, fonts[i], (int)Math.Max(1, lineWidth - textStart), left).Height) + (kinds[i] == "item" ? 4 : 0);
                    }
                    else
                        heights[i] = (float)Math.Ceiling(graphics.MeasureString(sample, fonts[i], (int)lineWidth, left).Height);
                }
                return heights;
            };

            using (var graphics = document.PrinterSettings.CreateMeasurementGraphics())
            {
                graphics.PageUnit = GraphicsUnit.Display;
                float total = 0;
                foreach (float lineHeight in measure(graphics, width - margin * 2)) total += lineHeight;
                int height = Math.Max(200, (int)Math.Ceiling(total) + margin * 2 + 40);
                document.DefaultPageSettings.PaperSize = new PaperSize("Sithinem ticket", width, Math.Min(height, 32700));
            }

            int next = 0;
            document.PrintPage += (sender, args) =>
            {
                Graphics g = args.Graphics;
                g.PageUnit = GraphicsUnit.Display;
                float safeWidth = Math.Min(width - margin * 2, args.MarginBounds.Width);
                float safeHeight = args.MarginBounds.Height;
                if (safeWidth <= 0 || safeHeight <= 0)
                    throw new InvalidOperationException("Le format papier du pilote est incompatible avec le ticket.");
                float indent = indentOf(g);
                float[] heights = measure(g, safeWidth);
                float y = 0;
                int first = next;
                while (next < count && (next == first || y + heights[next] <= safeHeight))
                {
                    // A single line taller than the page is clipped rather than blocking the ticket.
                    float lineHeight = Math.Min(heights[next], safeHeight - y);
                    string kind = kinds[next];
                    if (kind == "rule")
                    {
                        float middle = y + lineHeight / 2;
                        g.DrawLine(pen, 0, middle, safeWidth, middle);
                    }
                    else if (kind == "item" || kind == "sub")
                    {
                        float start = startOf(g, next);
                        if (boxed[next])
                        {
                            float side = boxSide(g, fonts[next]);
                            float boxX = kind == "sub" ? start - boxRoom(g, fonts[next]) : 0;
                            g.DrawRectangle(pen, boxX + 1, y + 3, side, side);
                        }
                        if (kind == "item")
                        {
                            if (quantities[next] != null)
                                g.DrawString(quantities[next], fonts[next], Brushes.Black, new RectangleF(start, y, indent, lineHeight), left);
                            start += indent;
                        }
                        g.DrawString(bodies[next], fonts[next], Brushes.Black,
                            new RectangleF(start, y, Math.Max(1, safeWidth - start), lineHeight), left);
                    }
                    else
                    {
                        g.DrawString(bodies[next], fonts[next], Brushes.Black,
                            new RectangleF(0, y, safeWidth, lineHeight), kind == "title" || kind == "center" ? center : left);
                    }
                    y += heights[next];
                    next++;
                }
                args.HasMorePages = next < count;
            };
            document.Print();
        }
    }
}
