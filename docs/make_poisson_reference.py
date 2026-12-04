# Generates docs/OpenPantry-Poisson-GLM-Reference.pdf.
#
# A standing reference for why the Order Report's demand model is a
# quasi-Poisson GLM. Written to be read cold, months from now, by someone
# deciding whether to keep, replace, or tune the forecast — so it leads with
# the payoff, states plainly what the Poisson is NOT responsible for (the
# recurring confusion), and records the alternatives that were considered.
#
# Built from this script alone — edit the story below and re-run
# (python make_poisson_reference.py) to publish a new edition. Requires
# reportlab and the Arial/Consolas TTFs that ship with Windows.
#
# Design deliberately mirrors make_admin_handbook.py (olive kickers, brown
# headings with a tan rule, colored callouts, dark code blocks) so the two
# documents read as one family. No cover page: this is a reference sheet.
import os

from reportlab.lib.pagesizes import letter
from reportlab.lib.units import inch
from reportlab.lib.colors import HexColor, white
from reportlab.lib.enums import TA_CENTER
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.platypus import (
    BaseDocTemplate, PageTemplate, Frame, Paragraph, Spacer,
    Table, TableStyle, HRFlowable, KeepTogether,
)
from reportlab.lib.styles import ParagraphStyle

HERE = os.path.dirname(os.path.abspath(__file__))
OUT  = os.path.join(HERE, "OpenPantry-Poisson-GLM-Reference.pdf")

# ---------------------------------------------------------------- fonts
FONTS = r"C:\Windows\Fonts"
pdfmetrics.registerFont(TTFont("Arial", os.path.join(FONTS, "arial.ttf")))
pdfmetrics.registerFont(TTFont("Arial-Bold", os.path.join(FONTS, "arialbd.ttf")))
pdfmetrics.registerFont(TTFont("Arial-Italic", os.path.join(FONTS, "ariali.ttf")))
pdfmetrics.registerFont(TTFont("Arial-BoldItalic", os.path.join(FONTS, "arialbi.ttf")))
pdfmetrics.registerFontFamily(
    "Arial", normal="Arial", bold="Arial-Bold",
    italic="Arial-Italic", boldItalic="Arial-BoldItalic")
pdfmetrics.registerFont(TTFont("Consolas", os.path.join(FONTS, "consola.ttf")))

# ---------------------------------------------------------------- palette
OLIVE     = HexColor("#7d9a2d")
BROWN     = HexColor("#6b4e16")
BODY      = HexColor("#3d3d3d")
GRAY      = HexColor("#777777")
RULE_TAN  = HexColor("#d8cda6")
INFO_BG   = HexColor("#ddebfa"); INFO_BAR = HexColor("#2f6db5")
WARN_BG   = HexColor("#f7ded8"); WARN_BAR = HexColor("#c0503e")
GOOD_BG   = HexColor("#e6edd6"); GOOD_BAR = HexColor("#6b8e23")
CODE_BG   = HexColor("#2b2b2b")
CODE_FG   = HexColor("#b8cc7a")
HEAD_BG   = HexColor("#efe9d8")
ZEBRA     = HexColor("#faf8f2")

# ---------------------------------------------------------------- styles
def ps(name, **kw):
    base = dict(fontName="Arial", fontSize=10.5, leading=15, textColor=BODY)
    base.update(kw)
    return ParagraphStyle(name, **base)

S = {
    "kicker": ps("kicker", fontName="Arial-Bold", fontSize=9, leading=12,
                 textColor=OLIVE, spaceBefore=9, spaceAfter=2),
    "h1":     ps("h1", fontName="Arial-Bold", fontSize=15.5, leading=19,
                 textColor=BROWN, spaceBefore=2, spaceAfter=4),
    "lead":   ps("lead", fontSize=12, leading=17, spaceBefore=5, spaceAfter=5),
    "body":   ps("body", fontSize=10.2, leading=14.2, spaceBefore=3, spaceAfter=3),
    "quote":  ps("quote", fontName="Arial-Italic", fontSize=11.5, leading=16,
                 leftIndent=18, textColor=HexColor("#55524a"),
                 spaceBefore=7, spaceAfter=7),
    "bullet": ps("bullet", spaceBefore=2.5, spaceAfter=2.5, leftIndent=16,
                 bulletIndent=4),
    "boxk":   ps("boxk", fontName="Arial-Bold", fontSize=8.8, leading=12),
    "boxb":   ps("boxb", fontSize=9.6, leading=13.5),
    "th":     ps("th", fontName="Arial-Bold", fontSize=9.2, leading=12.5,
                 textColor=BROWN),
    "td":     ps("td", fontSize=9.4, leading=13),
    "foot":   ps("foot", fontSize=8.5, leading=11.5, textColor=GRAY,
                 spaceBefore=5),
}

def code(t):    return '<font face="Consolas" color="#8a7040">%s</font>' % t
def kicker(t):  return Paragraph(t, S["kicker"])
def h1(t):
    return [Paragraph(t, S["h1"]),
            HRFlowable(width="100%", thickness=0.8, color=RULE_TAN,
                       spaceBefore=1, spaceAfter=7)]
def body(t):    return Paragraph(t, S["body"])
def lead(t):    return Paragraph(t, S["lead"])
def quote(t):   return Paragraph(t, S["quote"])
def foot(t):    return Paragraph(t, S["foot"])
def bullet(t):
    return Paragraph('<bullet><font color="#7d9a2d">\u2022</font></bullet>' + t,
                     S["bullet"])

def callout(kick, text, bg, bar, kcolor):
    kstyle = ParagraphStyle("bk", parent=S["boxk"], textColor=kcolor)
    inner = [Paragraph(kick, kstyle), Spacer(1, 2), Paragraph(text, S["boxb"])]
    t = Table([[inner]], colWidths=[6.55 * inch])
    t.setStyle(TableStyle([
        ("BACKGROUND",    (0, 0), (-1, -1), bg),
        ("LINEBEFORE",    (0, 0), (0, -1), 3, bar),
        ("LEFTPADDING",   (0, 0), (-1, -1), 12),
        ("RIGHTPADDING",  (0, 0), (-1, -1), 12),
        ("TOPPADDING",    (0, 0), (-1, -1), 9),
        ("BOTTOMPADDING", (0, 0), (-1, -1), 9),
    ]))
    return KeepTogether([Spacer(1, 5), t, Spacer(1, 5)])

def info(k, t): return callout(k, t, INFO_BG, INFO_BAR, INFO_BAR)
def warn(k, t): return callout(k, t, WARN_BG, WARN_BAR, HexColor("#a53c2c"))
def good(k, t): return callout(k, t, GOOD_BG, GOOD_BAR, HexColor("#5a7d1e"))

def codeblock(lines):
    style = ParagraphStyle("code", fontName="Consolas", fontSize=9.5,
                           leading=13.5, textColor=CODE_FG)
    t = Table([[[Paragraph(l, style) for l in lines]]], colWidths=[6.55 * inch])
    t.setStyle(TableStyle([
        ("BACKGROUND",    (0, 0), (-1, -1), CODE_BG),
        ("LEFTPADDING",   (0, 0), (-1, -1), 14),
        ("RIGHTPADDING",  (0, 0), (-1, -1), 14),
        ("TOPPADDING",    (0, 0), (-1, -1), 12),
        ("BOTTOMPADDING", (0, 0), (-1, -1), 12),
    ]))
    return KeepTogether([Spacer(1, 4), t, Spacer(1, 4)])

def datatable(header, rows, widths):
    """Header row on tan, tan rules between rows, subtle zebra striping."""
    data = [[Paragraph(c, S["th"]) for c in header]]
    data += [[Paragraph(c, S["td"]) for c in r] for r in rows]
    t = Table(data, colWidths=[w * inch for w in widths], repeatRows=1)
    style = [
        ("BACKGROUND",    (0, 0), (-1, 0), HEAD_BG),
        ("VALIGN",        (0, 0), (-1, -1), "TOP"),
        ("LEFTPADDING",   (0, 0), (-1, -1), 9),
        ("RIGHTPADDING",  (0, 0), (-1, -1), 9),
        ("TOPPADDING",    (0, 0), (-1, -1), 4.5),
        ("BOTTOMPADDING", (0, 0), (-1, -1), 4.5),
        ("LINEBELOW",     (0, 0), (-1, 0), 0.8, RULE_TAN),
    ]
    for r in range(1, len(data)):
        if r % 2 == 0:
            style.append(("BACKGROUND", (0, r), (-1, r), ZEBRA))
        if r < len(data) - 1:
            style.append(("LINEBELOW", (0, r), (-1, r), 0.5, RULE_TAN))
    t.setStyle(TableStyle(style))
    return KeepTogether([Spacer(1, 3), t, Spacer(1, 4)])

# ---------------------------------------------------------------- document
doc = BaseDocTemplate(
    OUT, pagesize=letter,
    leftMargin=0.98 * inch, rightMargin=0.98 * inch,
    topMargin=0.62 * inch, bottomMargin=0.62 * inch,
    title="Why a Poisson GLM",
    author="Bruce Alexander \u2022 Chromagic Development")
frame = Frame(doc.leftMargin, doc.bottomMargin, doc.width, doc.height,
              leftPadding=0, rightPadding=0, topPadding=0, bottomPadding=0)
doc.addPageTemplates([PageTemplate(id="page", frames=[frame])])

E = []

# ================================================================ masthead
E.append(Paragraph(
    '<font face="Arial-Bold" size="19" color="#7cb342">Open</font>'
    '<font face="Arial-Bold" size="19" color="#5d4a12">Pantry</font>'
    '<font face="Arial" size="19" color="#999999">  \u2014  Why a Poisson GLM</font>',
    ParagraphStyle("mast", leading=24)))
E.append(Paragraph(
    '<font size="10" color="#777777">Demand forecasting reference '
    '\u2022 Order Report \u2022 reports/order_report/forecast.php</font>',
    ParagraphStyle("sub", fontName="Arial", leading=15, spaceBefore=2)))
E.append(HRFlowable(width="100%", thickness=1.2, color=RULE_TAN,
                    spaceBefore=8, spaceAfter=4))

# ================================================================ short answer
E.append(kicker("THE SHORT ANSWER"))
E += h1("Safety stock must be sized for the level being forecast")
E.append(lead(
    "Safety stock is Z\u00b7\u221aVar. Sizing it requires the variance of the demand "
    "actually being ordered for \u2014 which, for a seasonal or growing item, is a "
    "level that has not recently been observed. A Poisson GLM supplies a variance "
    "that follows the forecast to that level. A constant-variance model cannot."))
E.append(good("IN ONE LINE",
    "Poisson lets the buffer breathe with the season. Gaussian freezes it at the "
    "yearly average."))

# ================================================================ payoff
E.append(kicker("THE PAYOFF"))
E += h1("What level-responsiveness is worth")
E.append(body(
    "Bottled water moving 5/day in winter and 20/day in summer. Fourteen-day "
    "order, Z = 1.65, \u03c6 = 2."))
E.append(datatable(
    ["Season", "Forecast", "Poisson buffer", "Constant-variance buffer"],
    [["Winter \u2014 5/day",  "70",  "19.5", "30.9"],
     ["Summer \u2014 20/day", "280", "39.1", "30.9"]],
    [1.75, 1.15, 1.75, 1.9]))
E.append(body(
    "The Poisson buffer doubles as demand quadruples \u2014 spread grows as "
    "\u221a4 = 2. The constant-variance buffer was fitted once across the whole "
    "year and lands near the annual average in both seasons: roughly "
    "<b>58% too much stock in winter</b> and <b>21% too little in summer</b>, "
    "with the shortfall falling in the season most likely to run out."))

# ================================================================ rolling window
E.append(kicker("AGAINST THE ROLLING WINDOW"))
E += h1("What the GLM adds over the 30-day Velocity Window")
E.append(body(
    "The constant-variance column above is a whole-year regression. It is "
    "<b>not</b> the trailing-average fallback, which measures ADV and σ over "
    "the last Velocity Window days (30 by default) and so already follows the "
    "season: in mid-winter its buffer is built from winter days. Against that "
    "method the GLM's advantage is narrower, and it falls in three places."))
E.append(bullet(
    "<b>Lag.</b> A 30-day window describes demand centered about 15 days ago; a "
    "14-day order covers demand centered about 7 days ahead — a three-week "
    "gap. Mid-season, with the level flat, the gap costs nothing. On a seasonal "
    "ramp it shows up in both the forecast and the buffer."))
E.append(bullet(
    "<b>Estimation noise.</b> The fallback's σ is measured over distribution "
    "days only. A pantry open three days a week has about 13 of them in a 30-day "
    "window, and a standard deviation from 13 points carries roughly ±20% "
    "error before any heavy tail. One household taking several cases lifts "
    "σ for exactly 30 days, then drops off all at once. φ is a ratio "
    "pooled over every weekly bucket of history, so the same day is diluted "
    "across the year instead of carrying a month."))
E.append(bullet(
    "<b>Trend counted as noise.</b> If demand climbs inside the window, the "
    "climb widens σ though none of it is randomness. The GLM models the "
    "climb, so it never reaches φ."))
E.append(body(
    "Bottled water in late spring: the last 30 days averaged 10/day with a daily "
    "variance of 20 (σ ≈ 4.47/day); the model expects 15/day over the "
    "next 14 days. Z = 1.65, φ = 2."))
E.append(datatable(
    ["Method", "Forecast", "Buffer", "Par level"],
    [["30-day window", "140 = 10 × 14",
      "27.6 = 1.65 × 4.47 × √14", "168"],
     ["GLM", "210 = 15 × 14",
      "33.8 = 1.65 × √(2 × 210)", "244"]],
    [1.35, 1.45, 2.6, 1.15]))
E.append(body(
    "Of the 76-unit gap, 70 is the forecast and only 6 the buffer: on a ramp the "
    "lag in the mean matters far more than the lag in the variance. The GLM's own "
    "level is a recent window too — β<sub>0</sub> is anchored to the "
    "last 4 full weeks — so what it adds is the projection from that window "
    "to the order's horizon, plus a variance that needs no window of its own."))
E.append(good("THE DIVISION OF LABOR",
    "<b>The forecast is the recent part:</b> anchored to the last 4 weeks and "
    "carried forward by trend and season. <b>φ is the stable part:</b> one "
    "ratio learned from all history. Lead-time variance = φ × Forecast "
    "joins them, so the buffer moves with the forecast without a 30-day sample "
    "of its own."))
E.append(warn("WHERE THE WINDOW WINS",
    "It needs only 7 days of history, where the GLM needs 60 days and 10 weekly "
    "buckets. And it notices within a month when demand becomes more or less "
    "lumpy — a new per-household limit, a different case size — while "
    "φ, pooled over all history, is slow to. Mid-season on a steady item "
    "the two give similar buffers."))

# ================================================================ ingredients
E.append(kicker("THE THREE INGREDIENTS"))
E += h1("Family, link, and design matrix are independent choices")
E.append(datatable(
    ["Ingredient", "Choice here", "What it governs"],
    [["family", "quasi-Poisson",
      "How observations scatter around \u03bc. Sets the IRLS weight "
      "w = \u03bc and Var = \u03c6\u00b7\u03bc."],
     ["link", "log",
      "Maps the linear predictor \u03b7 to \u03bc. Makes effects multiplicative "
      "and keeps \u03bb &gt; 0 under extrapolation."],
     ["design matrix", "[1, trend, sin/cos \u2026]",
      "What \u03b7 is composed of. Fourier seasonality lives here, gated on "
      "history span."]],
    [1.15, 1.35, 4.05]))
E.append(body(
    "They compose, but none depends on the others \u2014 any one can be swapped. "
    "In the fit loop they are adjacent lines: " + code("$mu = exp($eta)") +
    " is the link; " + code("$w = $mu") + " is the family. Log is the "
    "<i>canonical</i> link for Poisson, which is why the general IRLS weight "
    "collapses to exactly \u03bc and the solver stays short enough to hand-roll "
    "in dependency-free PHP."))

# ================================================================ why this family
E.append(kicker("WHY THIS FAMILY"))
E += h1("Why variance should scale with the mean here")
E.append(body(
    "Choosing Poisson means choosing the exponent 1 in Var = φ·μ<super>p</super>. "
    "That is not an arbitrary pick — it follows from the structure of how a "
    "pantry is actually used. Households arrive independently of one another, and "
    "each takes a variable number of items."))
E.append(codeblock([
    "N ~ Poisson(λ)    households arriving in the period",
    "X_i              items taken by household i  (mean m, variance v)",
    "T = Σ X_i         total demand",
    "",
    "E[T]   = λm",
    "Var[T] = λ(v + m²)",
    "",
    "Var[T] / E[T] = (v + m²) / m    ← constant, independent of λ",
]))
E.append(body(
    "Here <b>λ is the expected number of households arriving in the period</b> "
    "— the mean of the Poisson arrival count N, which itself varies from "
    "period to period around it. Because the ratio on the last line does not "
    "involve λ, it is the same for a busy period and a slow one, and the same "
    "for a week and a fortnight: λ simply scales with the length of the window "
    "and cancels out."))
E.append(info("TWO DIFFERENT λ’S",
    "In this derivation λ counts <i>households</i>. In "
    + code("forecast.php") + " and in the formulas later in this document, "
    "λ(t) is the expected <i>item demand per day</i> — in the terms above, "
    "households per day × m. Same letter, different quantity: the model "
    "never sees households, only the items they take."))
E.append(body(
    "Variance comes out <b>exactly proportional to the mean</b>, and the constant "
    "of proportionality is φ. So φ is not a fudge factor bolted on to rescue a "
    "bad assumption — it is the average basket size inflated by its own "
    "variability. A pantry whose households take three items on average "
    "(m = 3, v = 2) predicts φ = 3.67; φ = 1 arises only in the degenerate case "
    "where every household takes exactly one item. Over-dispersion is the "
    "expected state, not a defect."))
E.append(warn("STATUS OF THIS CLAIM",
    "This is a <b>structural argument, not an empirical finding.</b> It rests on "
    "assumptions — arrivals independent, basket size uncorrelated with the "
    "arrival rate — that are plausible for a pantry but have not been checked "
    "against the data.<br/><br/>"
    "The exponent is directly testable: bin the fitted buckets by μ, take the "
    "empirical variance within each bin, and regress log(Var) on log(μ). The "
    "slope is p — near 1 vindicates Poisson, near 2 points to Gamma or Tweedie, "
    "near 0 to Gaussian. That test needs fits spanning a range of demand levels, "
    "so it cannot run until well after the first fits appear."))
E.append(body(
    "<b>Where the argument is thinnest:</b> produce weighed in lbs. If the amount "
    "distributed is set by what the delivery truck brings rather than by what "
    "households request, that is a supply constraint rather than an arrival "
    "process, and there is no reason to expect an exponent of 1. Produce is the "
    "first place to look if that test ever comes back far from p = 1."))

# ================================================================ objection
E.append(kicker("THE COMMON OBJECTION"))
E += h1("Why \u03c6 does not make the Poisson redundant")
E.append(body(
    "\u03c6 is one scalar per item, fitted from Pearson residuals. It can rescale "
    "a relationship; it cannot create one. Posed the question that actually "
    "matters, a single number has no answer:"))
E.append(quote(
    "\u201c\u03c3 was 3.1 when demand ran 4/day. What is \u03c3 at 15/day?\u201d"))
E.append(body("Var = \u03c6\u00b7\u03bc answers it in one multiplication:"))
E.append(codeblock([
    "from history:   \u03c6 = 3.1\u00b2 / 4      = 2.4",
    "at 15/day:      Var = 2.4 \u00d7 15    = 36",
    "                \u03c3   = \u221a36        = 6.0",
]))
E.append(datatable(
    ["", "Supplies", "Level-dependent?"],
    [["Poisson", "Variance proportional to \u03bc",
      "<b>Yes</b> \u2014 this is the part that transfers"],
     ["\u03c6", "The constant of proportionality",
      "No \u2014 one number, fitted from all buckets"]],
    [0.85, 2.4, 3.3]))
E.append(body(
    "So \u03c6 is not correcting a mistake in the Poisson; it fills the one blank "
    "the Poisson deliberately leaves. Pure Poisson hardcodes that constant at "
    "1.0, which is usually wrong. Quasi-Poisson keeps the proportionality \u2014 "
    "the useful half \u2014 and measures the constant instead of assuming it."))
E.append(body(
    "Measured against known variability, the shape-plus-scale split reproduced "
    "true spread within <b>0.88\u20131.01\u00d7</b> across every demand pattern "
    "tested, including produce at \u03c6 \u2248 0.06 \u2014 a case where pure "
    "Poisson would have over-buffered by 4\u00d7."))

# ================================================================ combining
E.append(kicker("FROM FIT TO BUFFER"))
E += h1("How trend, seasonality, and \u03c6 reach safety stock")
E.append(body(
    "\u03c6 is never multiplied against the trend line. Trend and seasonality do "
    "one job and \u03c6 does another; they meet in a single step:"))
E.append(codeblock([
    "1. trend + seasonality  \u2192  Forecast F = \u03a3 \u03bb(today+d) over the lead time",
    "2. \u03c6                     \u2192  Var = \u03c6 \u00d7 F",
    "3. Z                     \u2192  Safety = Z \u00d7 \u221a(\u03c6 \u00d7 F)",
]))
E.append(bullet(
    "<b>Trend and seasonality reach safety stock only through F</b>, and the "
    "square root damps them. If growth or the season doubles the forecast, the "
    "buffer grows by \u221a2 \u2248 1.41\u00d7, not 2\u00d7."))
E.append(bullet(
    "<b>\u03c6 is one constant per item.</b> It does not vary over time or with "
    "the trend. That is legitimate because, as derived above, the variance-to-mean "
    "ratio does not depend on the level or on the window length \u2014 so a \u03c6 "
    "measured on weekly buckets applies unchanged to a 10- or 14-day lead time."))
E.append(bullet(
    "<b>G and S are readouts, not multipliers.</b> The Order Report displays "
    "them, but growth and seasonality are already inside F; nothing is scaled "
    "by them a second time."))
E.append(body(
    "<b>Seasonality is not estimated from the Pearson residuals.</b> It comes "
    "from the sin/cos terms in the design matrix, fitted together with the trend. "
    "The Pearson residuals are computed afterwards, against a fitted mean that "
    "already contains both, and are used only to measure \u03c6:"))
E.append(codeblock([
    "r_i = (y_i \u2212 \u03bc_i) / \u221a\u03bc_i",
    "\u03c6 = \u03a3 r_i\u00b2 / (n \u2212 p)",
]))
E.append(body(
    "y<sub>i</sub> is a week's observed demand, \u03bc<sub>i</sub> the model's "
    "fitted value for that week, n the number of weekly buckets, and p the "
    "number of coefficients (intercept, trend, and two per harmonic)."))
E.append(bullet(
    "<b>Seasonal swings the model expects are not counted as noise.</b> A big "
    "December week that the seasonal terms predicted leaves a small residual, so "
    "it neither inflates \u03c6 nor pads the buffer."))
E.append(bullet(
    "<b>Each week is judged against its own expected level.</b> Dividing by "
    "\u221a\u03bc means a miss of 10 items counts for less in a busy season "
    "(\u03bc = 100) than in a slow one (\u03bc = 10) \u2014 the Var = \u03c6\u00b7\u03bc "
    "assumption applied to the measurement itself."))
E.append(bullet(
    "<b>Seasonal terms cost degrees of freedom.</b> Each harmonic adds a sin and "
    "a cos to p, so the divisor n \u2212 p keeps \u03c6 from being understated "
    "by a model that has bent itself to fit the data."))
E.append(warn("WHILE AN ITEM IS TREND-ONLY",
    "Until an item has 330 days of history it is fitted with harmonics = 0, so "
    "there are no seasonal terms to absorb seasonal swings. Those swings land in "
    "the residuals and inflate \u03c6, making the buffer larger than a seasonal "
    "fit would \u2014 the safe direction to be wrong. The same mechanism pads "
    "\u03c6 for an item whose history steps up: \u03c6 is measured on the "
    "unanchored fit, which misses the step."))

# ================================================================ scope
E.append(kicker("SCOPE"))
E += h1("What the Poisson is <i>not</i> responsible for")
E.append(warn("RECURRING CONFUSIONS",
    "<b>\u03bb staying positive is the log link, not the family.</b> A Poisson GLM "
    "with an identity link can produce a negative fitted mean; a Gaussian GLM with "
    "a log link cannot. Multiplicative trend and seasonality are likewise the "
    "link.<br/><br/>"
    "<b>The size of the variance is \u03c6</b>, not the family.<br/><br/>"
    "<b>No Poisson probability mass function is ever evaluated.</b> "
    "Quasi-likelihood specifies only the mean\u2013variance relation, so "
    "quasi-Poisson is not, strictly speaking, a distribution at all."))
E.append(body(
    "The family's entire contribution is <b>Var(\u03bc) = \u03bc</b> \u2014 variance "
    "rises with level. Non-negativity and discreteness of the response are why "
    "that relationship tends to hold empirically for count data; they are not "
    "separate benefits the family delivers."))
E.append(body(
    "It follows that the Poisson earns nothing in a model that does not "
    "extrapolate. With no trend and no seasonality, \u03bc never moves, and a "
    "variance that tracks \u03bc is indistinguishable from a plain empirical one."))

# ================================================================ alternatives
E.append(kicker("ALTERNATIVES"))
E += h1("Other families that would also work")
E.append(datatable(
    ["Family", "Var(\u03bc)", "Verdict"],
    [["Gaussian", "\u03c6",
      "<b>Rejected</b> \u2014 no \u03bc in the formula, so the buffer cannot "
      "follow the forecast."],
     ["Gamma", "\u03c6\u03bc\u00b2",
      "<b>Rejected</b> \u2014 requires y &gt; 0; pantry data is full of zero weeks."],
     ["Negative binomial", "\u03bc + \u03bc\u00b2/k",
      "Viable \u2014 handles zeros, but costs a second parameter, k."],
     ["Tweedie (1 &lt; p &lt; 2)", "\u03c6\u03bc<super>p</super>",
      "Viable \u2014 best fit for produce in lbs, but p must be estimated."],
     ["quasi-Poisson", "\u03c6\u03bc",
      "<b>Chosen</b> \u2014 one scalar, closed-form from Pearson residuals."]],
    [1.45, 1.05, 4.05]))
E.append(body(
    "Poisson also has an aggregation property the others lack. Because "
    "Var = \u03c6\u00b7\u03bc is linear in \u03bc, variance over a multi-day horizon "
    "is \u03c6\u00b7\u03a3\u03bb = \u03c6\u00b7Forecast \u2014 a single multiplication. "
    "Under Gamma or Tweedie the horizon aggregation needs every day's rate "
    "individually."))

# ================================================================ openpantry
E.append(kicker("IN OPENPANTRY"))
E += h1("Where this lives, and when it applies")
E.append(codeblock([
    "Par Level     = Forecast(LT) + Safety Stock",
    "Forecast(LT)  = \u03a3 \u03bb(today+d)   for d = 1..LT",
    "Safety Stock  = Z \u00d7 \u221a( \u03c6 \u00d7 Forecast(LT) )",
]))
E.append(body(
    "Implemented in " + code("reports/order_report/forecast.php") + " \u2014 "
    + code("op_glm_fit_series()") + " fits the model, "
    + code("op_project_forecast()") + " projects it over the lead time. Items "
    "without enough history fall back to a trailing average in "
    + code("report_lib.php") + ", whose \u03c3 is measured over distribution days "
    "only so that closed-day zeros are not mistaken for demand volatility."))
E.append(body(
    "Before projecting, the fit is anchored. The trend is clamped to the G "
    "limits (0.33× to 3× a year), and β<sub>0</sub> is shifted "
    "so the model reproduces the item's observed total over its last 4 full "
    "weeks; the seasonal shape is kept. A log-linear trend through a step-up "
    "(a stray early scan, weeks of nothing, then steady demand) otherwise "
    "lands today's level far above the recent weeks: on November 2026 data the "
    "unanchored projection ran 3.5× the recent pace for packaged goods. "
    "φ still comes from the full fit."))
E.append(body(
    "The model is gated on how much history each item has. Seasonal richness "
    "scales with span, so the capability arrives in stages. History is counted "
    "from <b>Settings \u2192 Demand History Start</b>, set to 2027-01-01 so "
    "that the 2026 scanning ramp-up is left out:"))
E.append(datatable(
    ["Milestone", "Date", "Capability"],
    [["First fit possible", "2027-03-12",
      "Intercept + trend only (harmonics = 0)"],
     ["1 seasonal harmonic", "2027-11-27", "Annual cycle enters the model"],
     ["2 seasonal harmonics", "2028-06-24", "Sharper seasonal shape"]],
    [1.75, 1.25, 3.55]))
E.append(info("CURRENT STATUS (NOVEMBER 2026)",
    "Scan history begins 2026-08-10. On a 2026-11-20 snapshot the model fit "
    "665 of 1,520 items, trend only: G is live and S is 1.0. Those trends "
    "overstate demand. Scanning covered only about half to two-thirds of "
    "visits until early September, so the model reads the rise in coverage as "
    "growth, and 220 fits sit at the G = 3 cap, which now limits the "
    "projection as well as the column. Demand History Start removes "
    "that ramp. Once the date is set, every item uses the trailing-average "
    "fallback (no \u03c6 anywhere) until the first fits on 2027-03-12. That is "
    "the gates working on a young dataset, not a fault."))
E.append(foot(
    "Gates: span \u2265 60 days and \u2265 10 complete weekly buckets. Harmonics: "
    "330 days of span for one, 540 for two. Training window capped at 1100 days. "
    "Dates count from an item's first scan on or after Demand History Start "
    "(its first scan on record when the setting is blank), so an item first "
    "scanned later reaches each stage later. Scans before the start are ignored "
    "by the model only."))

# Glue each section's kicker + heading + rule to the flowable that follows, so
# a heading can never strand itself at the foot of a page ahead of its own
# content. Done as a post-pass so the story above stays flat and readable.
def glue_headings(story):
    out, i = [], 0
    while i < len(story):
        f = story[i]
        if (isinstance(f, Paragraph) and f.style.name == "kicker"
                and i + 3 < len(story)):
            # Flatten rather than nest: a KeepTogether inside a KeepTogether
            # makes reportlab give up and break the page instead of measuring.
            nxt = story[i + 3]
            tail = list(nxt._content) if isinstance(nxt, KeepTogether) else [nxt]
            out.append(KeepTogether(story[i:i + 3] + tail))
            i += 4
        else:
            out.append(f)
            i += 1
    return out

doc.build(glue_headings(E))
print("wrote", OUT)
