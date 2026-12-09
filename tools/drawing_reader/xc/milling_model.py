# Copied unchanged from HORUS (read-only source): C:\laragon\www\horus\scripts\render\xc\milling_model.py
# Copied 2026-12-09 for MI PRO port step P7 (docs/horus_asbuilt_port_spec_2026-12-09.md). Do not edit here;
# re-copy from the source and update tools/drawing_reader/SOURCE.md.
"""One milling measurement, with a derived total for the unchanged model P input."""
from decimal import Decimal as D

def derive(surface, construction, width, semantics, trench_width):
    out={'total':None,'status':'not_applicable','basis':''}
    if surface!='AS' or construction not in ('new_trench','excavation_only'):return out
    out['status']='missing_measurement'
    if width is None:return out
    width=D(str(width))
    if width==0:return {**out,'status':'no_milling','basis':'عرض الكشط المحفوظ صفر؛ لا توجد أعمال كشط'}
    if semantics=='total':
        if trench_width is not None and width<D(str(trench_width)):
            return {**out,'status':'invalid','basis':'عرض الكشط الشامل أقل من عرض الحفرية'}
        total=width;basis=f'{width.normalize():f} م — عرض الكشط الشامل'
    elif semantics=='extra':
        if trench_width is None:return {**out,'status':'missing_trench'}
        trench=D(str(trench_width));total=width+trench
        basis=f'{width.normalize():f} م إضافي + {trench.normalize():f} م عرض الحفرية = {total.normalize():f} م كلي'
    else:return {**out,'status':'missing_semantics'}
    return {'total':format(total.normalize(),'f'),'status':'derived','basis':basis}
def automatic(facts):
    # An existing explicit owner value predating this feature remains manual.
    return facts.get('maintained_width_mode')=='auto' or (facts.get('maintained_width_mode') is None and facts.get('maintained_street_width') is None)
def for_row(row, facts, measurement=None):
    from .engineering_rules import section
    r=dict(row);n=r.get('cable_count');trench=None
    if n is not None:
        trench=section(r.get('surface'),n,r.get('voltage'),facts.get('cable_mix') or [],facts.get('width'))[0]
    measurement=measurement or {'width':r.get('milling_extra'),'semantics':'extra'}
    out=derive(r.get('surface'),facts.get('construction'),measurement['width'],measurement['semantics'],trench)
    out['reference']=f"مشتق تلقائيًا من قياس المقطع {r['id']}؛ المصدر {r.get('document_sha','')} صفحة {r.get('page','')}؛ {out['basis']}" if out['total'] is not None else ''
    return out
