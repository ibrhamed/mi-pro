# Copied unchanged from HORUS (read-only source): C:\laragon\www\horus\scripts\render\xc\route_contacts.py
# Copied 2026-12-09 for MI PRO port step P1 (docs/horus_asbuilt_port_spec_2026-12-09.md). Do not edit here;
# re-copy from the source and update tools/drawing_reader/SOURCE.md.
"""Terminal contact, never proximity to text or the empty gap between symbols."""

def terminals(paths):
 from .cable_routes import route_graph
 graph,_=route_graph(paths)
 return [list(p[:2])for p,adj in graph.items()if len(adj)==1]
