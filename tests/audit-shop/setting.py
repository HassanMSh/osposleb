"""Ticks "Wholesale prices include VAT" by saving Settings > General the way the page sends it, and reads the saved value back.
Usage: python3 setting.py [main|clean] [off]"""
import re, sys
from lib import *
import run
def tick(s, on=True):
    """Saves Settings > General with the box on or off."""
    A = Session(s, "admin").login(); h = A.get("/config"); f = re.search(r'<form[^>]*id="general_config_form".*?</form>', h, re.S)[0]; box = re.search(r'<input[^>]*id="receiving_cost_includes_vat"[^>]*>', f)[0]
    data = [x for x in run.fields(f.replace("general_config_form", "item_form")) if x[0] != "receiving_cost_includes_vat"] + ([("receiving_cost_includes_vat", "receiving_cost_includes_vat")] if on else [])
    r = A.json("/config/saveGeneral", data); now = s.one("SELECT value FROM ospos_app_config WHERE `key`='receiving_cost_includes_vat'"); print("box was ticked:", "checked" in box, "| saved:", r["success"], "| now", now)
    if not r["success"] or now != str(int(on)): sys.exit("The setting was not saved.")
if __name__ == "__main__": tick(Shop(shop_name(sys.argv)), "off" not in sys.argv)
