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
    uses = set()
    for name, icon in catalog.items():
        if not re.fullmatch(r"[a-z][A-Za-z0-9]*", name):
            raise ValueError("invalid drawing name")
        if not isinstance(icon.get("uses"), dict) or not icon["uses"]:
            raise ValueError(f"{name} needs a use")
        for action, purpose in icon["uses"].items():
            if not re.fullmatch(r"[a-z][A-Za-z0-9]*", action) or not isinstance(purpose, str) or not purpose.strip():
                raise ValueError(f"{name} needs a named use")
            if action in uses:
                raise ValueError(f"{action} already has a drawing")
            uses.add(action)
        if not isinstance(icon.get("dynamic", False), bool):
            raise ValueError(f"{name} needs a boolean dynamic flag")
        shape = geometry(icon["svg"])
        if shape in seen:
            raise ValueError(f"{name} duplicates {seen[shape]}")
        seen[shape] = name


class IconTests(unittest.TestCase):
    def test_catalog(self):
        php = 'echo json_encode(require "web/icons.php", JSON_THROW_ON_ERROR);'
        registry = json.loads(subprocess.check_output(["php", "-r", php], cwd=ROOT))
        catalog = registry["drawings"]
        self.assertTrue(catalog)
        validate(catalog)
        expected = {action: {"drawing": name, "use": purpose, "svg": item["svg"], "size": item.get("size", 24)}
                    for name, item in catalog.items() for action, purpose in item["uses"].items()}
        self.assertEqual(expected, registry["symbols"])
        for drawing, actions in {
            "play": ["open", "firstUnread", "reopen", "unfile"],
            "device": ["devices"],
            "clipboard": ["copy", "paste"],
        }.items():
            for action in actions:
                self.assertEqual(expected[action]["drawing"], drawing)
                self.assertNotIn(action, catalog)

        web = ROOT / "web"
        scripts = "\n".join(f.read_text() for f in web.glob("*.js"))
        templates = (web / "shell.php").read_text() + (web / "dialogs.php").read_text()
        for name, icon in catalog.items():
            self.assertRegex(name, r"^[a-z][A-Za-z0-9]*$")
            self.assertIn(icon.get("size", 24), (20, 24))
            if icon.get("reserved"):
                self.assertNotIn("dynamic", icon)
            else:
                for action in icon["uses"]:
                    self.assertIn(f"'{action}'", scripts if icon.get("dynamic") else templates, action)
            for path in ET.fromstring(f"<svg>{icon['svg']}</svg>").iter("path"):
                self.assertFalse(path.get("d") in scripts + templates, f"Use the {name} icon")

    def test_refusals(self):
        icon = {"uses": {"add": "Add"}, "svg": '<path d="M1 2h3"/>'}
        for mutation, error in [
            ({"uses": {}}, "needs a use"),
            ({"uses": {"other": " "}}, "needs a named use"),
            ({"uses": {"add": "Another action"}}, "already has a drawing"),
            ({"svg": '<path d="M1,2 h3"/>'}, "duplicates"),
            ({"svg": '<path d="M1 2h4" onclick="run()"/>'}, "unexpected attributes"),
            ({"svg": '<path d="M1 2 https://example.org/"/>'}, "invalid path data"),
        ]:
            with self.subTest(mutation=mutation), self.assertRaisesRegex(ValueError, error):
                validate({"plus": icon, "other": {"uses": {"other": "Another action"}, **mutation}})


if __name__ == "__main__":
    unittest.main()
