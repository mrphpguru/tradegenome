"""Saved chart layouts of the multi-chart page (mockup 95): kept by name, checked, never trusted from the page."""
from bots.tradegenome_sentinel.home import layouts

M = {"xau", "xag", "cl", "natgas"}


def lay(name="Morning", **kw):
    return {"name": name, "layout": "4", "panes": [{"m": m, "tf": "15M", "g": 0} for m in ["xau", "xag", "cl", "natgas"]],
            "links": {"cross": True, "tf": True, "evil": True}, "text": "xlarge", "tools": False, **kw}


def test_a_layout_is_saved_by_name_and_replaced_by_the_same_name(tmp_path):
    f = tmp_path / "l.json"
    code, out = layouts.act(f, {"op": "save", "layout": lay()}, M)
    assert code == 200 and out["layouts"][0]["links"] == {"cross": True, "time": False, "group": False, "tf": True}
    assert out["layouts"][0]["tools"] is False and out["layouts"][0]["text"] == "xlarge"
    layouts.act(f, {"op": "save", "layout": lay(layout="2v")}, M)
    assert [(x["name"], x["layout"]) for x in layouts.load(f)] == [("Morning", "2v")]


def test_bad_layouts_are_refused_and_nothing_changes(tmp_path):
    f = tmp_path / "l.json"
    for bad in (lay(name=""), lay(layout="99"), lay(text="huge"),
                {**lay(), "panes": [{"m": "nope", "tf": "15M"}]}, {**lay(), "panes": [{"m": "xau", "tf": "15M; drop"}]}):
        code, out = layouts.act(f, {"op": "save", "layout": bad}, M)
        assert code == 400 and out["error"]
    assert layouts.load(f) == []


def test_delete_removes_only_that_name(tmp_path):
    f = tmp_path / "l.json"
    layouts.act(f, {"op": "save", "layout": lay("A")}, M)
    layouts.act(f, {"op": "save", "layout": lay("B")}, M)
    code, out = layouts.act(f, {"op": "delete", "name": "A"}, M)
    assert code == 200 and [x["name"] for x in out["layouts"]] == ["B"]
