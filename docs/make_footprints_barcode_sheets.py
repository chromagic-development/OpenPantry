# The two Footprints barcode sheets, one page each, sized for a laser scanner.
#
#   footprints-upc-barcodes.pdf   Menu Counter items: a mix of manufacturer
#                                 UPC/EAN numbers and prefix-2 in-store labels
#                                 (see make_barcode_sheets.py for how those
#                                 are numbered).
#   footprints-plu-barcodes.pdf   Produce PLU codes, scanned after weighing.
#
# Both are Code 128. The data below is what the earlier sheets carried,
# decoded bar by bar, so a rescan of any label sends exactly the same digits
# it always did.
#
# Sizing:
#
#   * Vector bars, not bitmaps. The old sheets squeezed barcode images into
#     their boxes, so bars that should match came out a pixel wider or
#     narrower at random. Uneven bar widths are what a laser decoder copes
#     with worst.
#   * X dimension 1/75 in (13.3 mil): GS1's nominal UPC module, and a whole
#     number of printer dots at both 300 dpi (4) and 600 dpi (8), so every bar
#     and space rounds the same way.
#   * Quiet zone 1/4 in each side, past Code 128's 10X minimum. The old PLU
#     sheet had about 5X, with the item name almost touching the bars.
#   * Pure black bars on white, and no digits printed across the bars.
#
# Print at 100% / "Actual size"; fit-to-page scaling shrinks the module.
#
#   python make_footprints_barcode_sheets.py
#   python make_footprints_barcode_sheets.py --only plu
#
import argparse
import os
import sys

from reportlab.graphics.barcode.code128 import Code128
from reportlab.lib.pagesizes import letter
from reportlab.lib.units import inch
from reportlab.pdfbase.pdfmetrics import stringWidth
from reportlab.pdfgen import canvas

from make_barcode_sheets import BROWN, GRAY, RULE_TAN, register_fonts

HERE = os.path.dirname(os.path.abspath(__file__))

UPC_ITEMS = [
    ("Butter - Salted",                     "200001000003"),
    ("Butter - Unsalted",                   "200002000002"),
    ("Butter - Plant-Based",                "200003000001"),
    ("Meal Prepared",                       "200028000000"),
    ("Sandwich Prepared",                   "041433026700"),
    ("Soup Prepared",                       "051000134592"),
    ("Salad Prepared",                      "0007774529801"),
    ("Snacks",                              "041268708017"),
    ("Kids Snacks - 16 and Under",          "200004000000"),
    ("Canned Cat Food",                     "050000574582"),
    ("Canned Dog Food",                     "017800159418"),
    ("Fish Sticks",                         "200006000008"),
    ("Ginger Sesame - Veggie Burgers",      "200005000009"),
    ("Halal Beef",                          "7894904255986"),
    ("Halal Chicken",                       "7891515465520"),
    ("Applesauce Cup",                      "014800000078"),
    ("Pork Loin",                           "027182126175"),
    ("Yogurt",                              "036632028488"),
    ("Kids Diapers (Wings) - Size 1",       "200007000007"),
    ("Kids Diapers (Wings) - Size 2",       "200008000006"),
    ("Kids Diapers (Wings) - Size 3",       "200009000005"),
    ("Kids Diapers (Wings) - Size 4",       "200010000001"),
    ("Kids Diapers (Wings) - Size 5",       "200011000000"),
    ("Kids Diapers (Wings) - Size 6",       "200012000009"),
    ("Kids Diapers (Pullups) - 2T-3T",      "200013000008"),
    ("Kids Diapers (Pullups) - 3T-4T",      "200014000007"),
    ("Kids Diapers (Pullups) - 4T-5T",      "200015000006"),
    ("Kids Diapers (Pullups) - 5T-6T",      "200016000005"),
    ("Adult Diapers - Small - Male",        "200017000004"),
    ("Adult Diapers - Small - Female",      "200018000003"),
    ("Adult Diapers - Medium - Male",       "200019000002"),
    ("Adult Diapers - Medium - Female",     "200020000008"),
    ("Adult Diapers - Large - Male",        "200021000007"),
    ("Adult Diapers - Large - Female",      "200022000006"),
    ("Adult Diapers - Large - Female (alt)", "200023000005"),
    ("Adult Diapers - X-Large - Male",      "200024000004"),
    ("Adult Diapers - X-Large - Female",    "200025000003"),
    ("Adult Diapers - 2XL/XXL - Male",      "200026000002"),
    ("Adult Diapers - 2XL/XXL - Female",    "200027000001"),
]

PLU_ITEMS = [
    ("Apples", "4133"), ("Asparagus", "4080"), ("Avocados", "4046"),
    ("Bananas", "4011"), ("Beets", "4539"), ("Bell Pepper", "4065"),
    ("Blackberries", "4239"), ("Blueberries", "4240"), ("Bok Choy", "4545"),
    ("Broccoli", "4060"), ("Brussels Sprouts", "4550"), ("Cabbage", "4069"),
    ("Cantaloupe", "4319"), ("Carrots", "4562"), ("Cauliflower", "4572"),
    ("Celery", "4070"), ("Chard Swiss", "4586"), ("Cherries", "4045"),
    ("Cilantro", "4889"), ("Clementines", "4450"), ("Collard Greens", "4614"),
    ("Corn", "4078"), ("Cucumbers", "4062"), ("Eggplant", "4081"),
    ("Garlic", "4608"), ("Grapefruit", "4283"), ("Grapes", "4022"),
    ("Green Beans", "4066"), ("Honeydew", "4034"), ("Kale", "4627"),
    ("Kiwifruit", "4030"), ("Lemons", "4053"), ("Lettuce Green Leaf", "4076"),
    ("Lettuce Red Leaf", "4075"), ("Lettuce Romaine", "4640"), ("Limes", "4048"),
    ("Mangos", "4051"), ("Mushrooms", "4085"), ("Nectarines", "4036"),
    ("Onions", "4093"), ("Oranges", "4012"), ("Peaches", "4044"),
    ("Pears", "4409"), ("Plums", "4040"), ("Potatoes", "4072"),
    ("Radishes", "4089"), ("Spinach", "4090"), ("Squash Butternut", "4759"),
    ("Squash Yellow", "4782"), ("Squash Zucchini", "4067"), ("Strawberries", "4028"),
    ("Sweet Potatoes", "4091"), ("Tomatoes", "4087"), ("Turnips", "4619"),
]

X_DIM = inch / 75          # 13.3 mil narrow module
QUIET = 0.25 * inch        # each side
COLS = 3
MARGIN_X = 0.4 * inch
MARGIN_TOP = 0.3 * inch
MARGIN_BOTTOM = 0.25 * inch
GUTTER = 3                 # points between cards


def symbol(value, bar_h):
    return Code128(value, barWidth=X_DIM, barHeight=bar_h, humanReadable=False,
                   quiet=True, lquiet=QUIET, rquiet=QUIET)


def page(path, doc_title, heading, items, draw_card):
    """Title block, then a COLS-wide grid of cards filling the rest of the page."""
    body, bold = register_fonts()
    page_w, page_h = letter
    rows = -(-len(items) // COLS)

    c = canvas.Canvas(path, pagesize=letter)
    c.setTitle(doc_title)
    c.setAuthor("OpenPantry")

    title_y = page_h - MARGIN_TOP - 12
    c.setFont(bold, 13)
    c.setFillColor(BROWN)
    c.drawCentredString(page_w / 2, title_y, heading)
    c.setFont(body, 7)
    c.setFillColor(GRAY)
    c.drawCentredString(page_w / 2, title_y - 10,
                        "Print at 100% (Actual size) - do not scale to fit.")

    grid_top = title_y - 16
    cell_w = (page_w - 2 * MARGIN_X) / COLS
    cell_h = (grid_top - MARGIN_BOTTOM) / rows
    card_w, card_h = cell_w - GUTTER, cell_h - GUTTER

    bar_h = None
    for i, (name, value) in enumerate(items):
        r, col = divmod(i, COLS)
        x = MARGIN_X + col * cell_w + GUTTER / 2
        y = grid_top - (r + 1) * cell_h + GUTTER / 2
        c.setStrokeColor(RULE_TAN)
        c.setLineWidth(0.5)
        c.setFillColorRGB(1, 1, 1)
        c.roundRect(x, y, card_w, card_h, 3, stroke=1, fill=1)
        bar_h = draw_card(c, body, bold, x, y, card_w, card_h, name, value)

    c.showPage()
    c.save()
    print("wrote %s (%d items, X %.1f mil, bars %.2f in tall)"
          % (path, len(items), X_DIM / inch * 1000, bar_h / inch))


def upc_card(c, body, bold, x, y, w, h, name, value):
    """Name across the top, symbol centred below it, digits under the bars."""
    name_size, digit_size = 8.5, 7
    pad_top, name_gap, digit_gap, pad_bottom = 3, 2.5, 1.5, 2.5
    bar_h = h - (pad_top + name_size + name_gap + digit_gap + digit_size + pad_bottom)
    cx = x + w / 2

    size = name_size
    while stringWidth(name, bold, size) > w - 8 and size > 6:
        size -= 0.25
    c.setFont(bold, size)
    c.setFillColor(BROWN)
    c.drawCentredString(cx, y + h - pad_top - name_size * 0.8, name)

    bc = symbol(value, bar_h)
    if bc.width > w:
        sys.exit("%s: %.2f in symbol does not fit a %.2f in card"
                 % (value, bc.width / inch, w / inch))
    c.setFillColorRGB(0, 0, 0)
    bc.drawOn(c, cx - bc.width / 2, y + pad_bottom + digit_size + digit_gap)

    c.setFont(body, digit_size)
    c.drawCentredString(cx, y + pad_bottom + 1, value)
    return bar_h


def plu_card(c, body, bold, x, y, w, h, name, value):
    """Name and PLU on the left, symbol on the right at full card height.

    A PLU symbol is short, so it fits beside the name; that leaves the whole
    row height for the bars. The left quiet zone separates the bars from the
    text.
    """
    pad_x, pad_y = 5, 3.5
    bar_h = h - 2 * pad_y
    bc = symbol(value, bar_h)       # its right quiet zone is the card's own margin
    text_w = w - bc.width - pad_x
    size = 10
    while stringWidth(name, bold, size) > text_w and size > 7:
        size -= 0.25
    mid = y + h / 2
    c.setFont(bold, size)
    c.setFillColor(BROWN)
    c.drawString(x + pad_x, mid + 1, name)
    c.setFont(body, 8)
    c.setFillColor(GRAY)
    c.drawString(x + pad_x, mid - 9, "PLU " + value)
    c.setFillColorRGB(0, 0, 0)
    bc.drawOn(c, x + w - bc.width, y + pad_y)
    return bar_h


def main(argv=None):
    ap = argparse.ArgumentParser(description="Footprints barcode sheets")
    ap.add_argument("--only", choices=("upc", "plu"), help="write just one sheet")
    args = ap.parse_args(argv)
    if args.only != "plu":
        page(os.path.join(HERE, "footprints-upc-barcodes.pdf"),
             "Footprints Menu Counter Barcodes",
             "Menu Counter item barcodes and items without barcodes",
             UPC_ITEMS, upc_card)
    if args.only != "upc":
        page(os.path.join(HERE, "footprints-plu-barcodes.pdf"),
             "Footprints Produce PLU Barcodes", "Produce PLU Barcodes",
             PLU_ITEMS, plu_card)
    return 0


if __name__ == "__main__":
    sys.exit(main())
