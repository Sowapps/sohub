#!/usr/bin/env python3
"""Check the shared icon catalog and its refusal cases.

@author Florent HAZARD <f.hazard@sowapps.com>
"""
import json
import re
import subprocess
import unittest
import xml.etree.ElementTree as ET
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
FIELDS = {"circle": {"cx", "cy", "r"}, "rect": {"x", "y", "width", "height"}, "path": {"d"}}
NUMBER = r"[-+]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)"
TOKEN = re.compile(rf"[MmLlHhVvCcSsQqTtAaZz]|{NUMBER}")


def geometry(fragment):
    svg = ET.fromstring(f"<svg>{fragment}</svg>")
    if not len(svg) or "".join(svg.itertext()).strip():
        raise ValueError("expected geometry without text")
    shapes = []
    for node in svg:
        if node.tag not in FIELDS or len(node):
            raise ValueError("unexpected element")
        attrs = dict(node.attrib)
        if node.tag == "path" and attrs.get("class") == "secondArrow":
            del attrs["class"]
        keys = set(attrs)
        if node.tag == "rect":
            keys.discard("rx")
        if keys != FIELDS[node.tag]:
            raise ValueError("unexpected attributes")
        if node.tag == "path":
            path = attrs["d"]
            tokens = TOKEN.findall(path)
            if (len(tokens) < 3 or tokens[0] not in ("M", "m")
                    or not all(re.fullmatch(NUMBER, value) for value in tokens[1:3])
                    or TOKEN.sub("", path).strip(" ,\n\t\r")):
                raise ValueError("invalid path data")
            attrs["d"] = tuple(tokens)
        elif any(not re.fullmatch(NUMBER, value) for value in attrs.values()):
            raise ValueError("invalid coordinate")
        shapes.append((node.tag, tuple(sorted(attrs.items()))))
    return tuple(sorted(shapes))


def validate(catalog):
    seen = {}
    for name, icon in catalog.items():
        if not isinstance(icon.get("use"), str) or not icon["use"].strip():
            raise ValueError(f"{name} needs a use")
        if not isinstance(icon.get("dynamic", False), bool):
            raise ValueError(f"{name} needs a boolean dynamic flag")
        shape = geometry(icon["svg"])
        if shape in seen:
            raise ValueError(f"{name} duplicates {seen[shape]}")
        seen[shape] = name


class IconTests(unittest.TestCase):
    def test_catalog(self):
        php = 'echo json_encode(require "web/icons.php", JSON_THROW_ON_ERROR);'
        catalog = json.loads(subprocess.check_output(["php", "-r", php], cwd=ROOT))
        self.assertTrue(catalog)
        validate(catalog)

        web = ROOT / "web"
        scripts = "\n".join(f.read_text() for f in web.glob("*.js"))
        templates = (web / "shell.php").read_text() + (web / "dialogs.php").read_text()
        for name, icon in catalog.items():
            self.assertRegex(name, r"^[a-z][A-Za-z0-9]*$")
            self.assertIn(icon.get("size", 24), (20, 24))
            if icon.get("reserved"):
                self.assertNotIn("dynamic", icon)
            else:
                self.assertTrue(f"'{name}'" in (scripts if icon.get("dynamic") else templates), name)
            for path in ET.fromstring(f"<svg>{icon['svg']}</svg>").iter("path"):
                self.assertFalse(path.get("d") in scripts + templates, f"Use the {name} icon")

    def test_refusals(self):
        icon = {"use": "Add", "svg": '<path d="M1 2h3"/>'}
        for mutation, error in [
            ({"use": " "}, "needs a use"),
            ({"svg": '<path d="M1,2 h3"/>'}, "duplicates"),
            ({"svg": '<path d="M1 2h4" onclick="run()"/>'}, "unexpected attributes"),
            ({"svg": '<path d="M1 2 https://example.org/"/>'}, "invalid path data"),
        ]:
            with self.subTest(mutation=mutation), self.assertRaisesRegex(ValueError, error):
                validate({"add": icon, "other": {**icon, **mutation}})


if __name__ == "__main__":
    unittest.main()
