<?php

namespace GraphTool;

class HtmlGenerator
{
    private const LAYER_COLORS = [
        'Route'        => ['bg' => '#14532d', 'border' => '#4ade80'],
        'Controller'   => ['bg' => '#1e3a5f', 'border' => '#60a5fa'],
        'Service'      => ['bg' => '#7c2d12', 'border' => '#fb923c'],
        'Repository'   => ['bg' => '#500724', 'border' => '#f472b6'],
        'Model'        => ['bg' => '#3b0764', 'border' => '#c084fc'],
        'Policy'       => ['bg' => '#083344', 'border' => '#22d3ee'],
        'Middleware'   => ['bg' => '#1c1917', 'border' => '#a8a29e'],
        'Command'      => ['bg' => '#1c1917', 'border' => '#d97706'],
        'Notification' => ['bg' => '#1e1b4b', 'border' => '#818cf8'],
        'External'     => ['bg' => '#1f2937', 'border' => '#6b7280'],
        'JS'           => ['bg' => '#1a2e05', 'border' => '#84cc16'],
    ];

    public static function generate(
        string $projectPath,
        array  $classNodes,
        array  $classEdges,
        array  $methodNodes,
        array  $methodEdges,
        string $generatedAt = ''
    ): string {
        if (!$generatedAt) $generatedAt = date('Y-m-d H:i:s');
        $projectName = htmlspecialchars(basename($projectPath));
        $cnJson     = self::toNodes($classNodes);
        $ceJson     = self::toEdges($classEdges);
        $mnJson     = self::toNodes($methodNodes);
        $meJson     = self::toEdges($methodEdges);
        $colorsJson = json_encode(self::LAYER_COLORS, JSON_UNESCAPED_UNICODE);
        return self::build($projectName, $generatedAt, $cnJson, $ceJson, $mnJson, $meJson, $colorsJson);
    }

    private static function toNodes(array $nodes): string
    {
        $out = [];
        foreach ($nodes as $n) {
            $out[] = ['data' => ['id' => $n['id'], 'label' => $n['label'], 'layer' => $n['layer']]];
        }
        return json_encode(array_values($out), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function toEdges(array $edges): string
    {
        $out = [];
        foreach ($edges as $e) {
            $out[] = ['data' => [
                'id'       => $e['source'] . '__' . $e['target'],
                'source'   => $e['source'],
                'target'   => $e['target'],
                'label'    => $e['label'],
                'weight'   => (int) $e['weight'],
                'edgeType' => $e['type'] ?? 'Directed',
            ]];
        }
        return json_encode(array_values($out), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function makeJs(
        string $colorsJson, string $cnJson, string $ceJson,
        string $mnJson, string $meJson
    ): string {
        // Nowdoc: no PHP variable interpolation — safe for JS $ signs
        $tpl = <<<'JSEOF'
(function(){
var COLORS=__COLORS__;
var classNodes=__CN__;
var classEdges=__CE__;
var methodNodes=__MN__;
var methodEdges=__ME__;
var def={bg:'#1f2937',border:'#6b7280'};
function col(l){return COLORS[l]||def;}
var legendEl=document.getElementById('legend');
var hidden=new Set();
Object.keys(COLORS).forEach(function(layer){
  var c=col(layer),div=document.createElement('div');
  div.className='lrow';div.dataset.layer=layer;
  div.innerHTML='<span class="dot" style="background:'+c.border+'"></span>'+layer;
  div.onclick=function(){toggleLayer(layer,div);};
  legendEl.appendChild(div);
});
var cy=null;
var currentFn=null;
var currentFrontendFn=null;
var currentView='function';
var lo={name:'cose',animate:false,randomize:false,nodeRepulsion:5500,idealEdgeLength:110,nodeDimensionsIncludeLabels:true,padding:40};
function buildEls(nodes,edges){
  var els=[];
  var nodeIds=new Set();
  nodes.forEach(function(n){
    var c=col(n.data.layer),d=Object.assign({},n.data,{bg:c.bg,border:c.border});
    els.push({data:d});
    nodeIds.add(n.data.id);
  });
  edges.forEach(function(e){
    if(nodeIds.has(e.data.source)&&nodeIds.has(e.data.target))els.push(e);
  });
  return els;
}
var sty=[
  {selector:'node',style:{label:'data(label)','background-color':'data(bg)','border-color':'data(border)','border-width':2,color:'#f1f5f9','font-size':11,'text-valign':'center','text-halign':'center',padding:8,shape:'roundrectangle','text-wrap':'wrap','text-max-width':130,'min-zoomed-font-size':9,'width':'label','height':'label'}},
  {selector:'edge',style:{label:'data(label)','curve-style':'bezier','target-arrow-shape':'triangle','line-color':'#334155','target-arrow-color':'#334155','font-size':9,color:'#94a3b8','text-background-color':'#0f172a','text-background-opacity':0.85,'text-background-padding':2,'min-zoomed-font-size':12,'width':'mapData(weight,1,10,1,4)',opacity:0.85}},
  {selector:'edge[edgeDir="in"]',style:{'line-color':'#56B4E9','target-arrow-color':'#56B4E9',color:'#7dd3fc'}},
  {selector:'edge[edgeDir="out"]',style:{'line-color':'#E69F00','target-arrow-color':'#E69F00',color:'#fcd34d'}},
  {selector:'edge[edgeType="js-call"]',style:{'line-color':'#a78bfa','target-arrow-color':'#a78bfa',color:'#c4b5fd','line-style':'dashed'}},
  {selector:'edge[edgeType="js-fn-call"]',style:{'line-color':'#0d9488','target-arrow-color':'#0d9488',color:'#5eead4','line-style':'dashed','line-dash-pattern':[4,2]}},
  {selector:'.lo',style:{opacity:0.06}},
  {selector:'.hi',style:{'border-color':'#fbbf24','border-width':3,opacity:1}},
  {selector:'node.hidden',style:{display:'none'}},
  {selector:'edge.hidden',style:{display:'none'}}
];
function initCy(els){
  if(cy)cy.destroy();
  cy=cytoscape({container:document.getElementById('cy'),elements:els,style:sty,layout:lo});
  cy.on('tap','node',function(evt){
    var n=evt.target,d=n.data(),panel=document.getElementById('panel');
    document.getElementById('ptitle').textContent=d.label;
    var nb=n.neighborhood().nodes();
    var html='Layer: <b style="color:#e2e8f0">'+(d.layer||'&mdash;')+'</b><br><code>'+d.id+'</code>';
    html+='<br><span style="color:#64748b">&larr; '+n.incomers().edges().length+' in &nbsp;&rarr; '+n.outgoers().edges().length+' out</span>';
    if(nb.length>0&&nb.length<=25){
      html+='<div class="conns">';
      nb.forEach(function(x){
        var l=x.data('label').replace(/\\/g,'\\\\').replace(/'/g,"\\'");
        html+='<div class="conn" onclick="doSearch(\''+l+'\')">&bull; '+x.data('label')+'</div>';
      });
      html+='</div>';
    }
    document.getElementById('pbody').innerHTML=html;
    panel.style.display='block';
    cy.elements().addClass('lo');
    n.removeClass('lo').addClass('hi');
    n.connectedEdges().removeClass('lo');
    n.neighborhood().nodes().removeClass('lo');
  });
  cy.on('tap',function(evt){
    if(evt.target===cy){cy.elements().removeClass('lo hi');document.getElementById('panel').style.display='none';}
  });
  hidden.forEach(function(layer){
    cy.nodes('[layer="'+layer+'"]').addClass('hidden');
    cy.edges().filter(function(e){
      return cy.$id(e.data('source')).hasClass('hidden')||cy.$id(e.data('target')).hasClass('hidden');
    }).addClass('hidden');
  });
  updateStats();
}
function updateStats(){
  if(!cy)return;
  document.getElementById('stats').textContent=cy.nodes(':visible').length+' nodes \xb7 '+cy.edges(':visible').length+' edges';
}
function toggleLayer(layer,el){
  if(hidden.has(layer)){
    hidden.delete(layer);el.classList.remove('muted');
    if(cy){
      cy.nodes('[layer="'+layer+'"]').removeClass('hidden');
      cy.edges().filter(function(e){
        return!cy.$id(e.data('source')).hasClass('hidden')&&!cy.$id(e.data('target')).hasClass('hidden');
      }).removeClass('hidden');
    }
  }else{
    hidden.add(layer);el.classList.add('muted');
    if(cy){
      cy.nodes('[layer="'+layer+'"]').addClass('hidden');
      cy.edges().filter(function(e){
        return cy.$id(e.data('source')).hasClass('hidden')||cy.$id(e.data('target')).hasClass('hidden');
      }).addClass('hidden');
    }
  }
  updateStats();
}
window.reLayout=function(){if(cy)cy.layout(lo).run();};
window.fitGraph=function(){if(cy)cy.fit(cy.nodes(':visible'),40);};
window.zoomIn=function(){if(cy)cy.zoom({level:cy.zoom()*1.25,renderedPosition:{x:cy.width()/2,y:cy.height()/2}});};
window.zoomOut=function(){if(cy)cy.zoom({level:cy.zoom()*0.8,renderedPosition:{x:cy.width()/2,y:cy.height()/2}});};
function buildFnList(q){
  var items=document.getElementById('fn-items');
  items.innerHTML='';
  var ql=q?q.toLowerCase():'';
  methodNodes.forEach(function(n){
    if(n.data.layer==='JS')return;
    if(ql&&n.data.label.toLowerCase().indexOf(ql)===-1)return;
    var div=document.createElement('div');
    div.className='fn-item'+(n.data.id===currentFn?' fn-selected':'');
    var parts=n.data.id.split('::');
    var cls=parts.length>1?parts[0]:'';
    div.innerHTML=n.data.label+(cls?'<span class="fn-cls"> ('+cls+')</span>':'');
    div.title=n.data.id;
    (function(id){div.onclick=function(){selectFn(id);};})(n.data.id);
    items.appendChild(div);
  });
}
window.filterFnList=function(q){if(currentView==='function'){buildFnList(q);}else{buildJsFnList(q);}};
function buildJsFnList(q){
  var items=document.getElementById('fn-items');
  items.innerHTML='';
  var ql=q?q.toLowerCase():'';
  var groups={};
  methodNodes.forEach(function(n){
    if(n.data.layer!=='JS')return;
    if(ql&&n.data.label.toLowerCase().indexOf(ql)===-1&&n.data.id.toLowerCase().indexOf(ql)===-1)return;
    var parts=n.data.id.split('::');
    var file=parts.length>=2?parts[1]:'unknown';
    if(!groups[file])groups[file]=[];
    groups[file].push(n);
  });
  Object.keys(groups).sort().forEach(function(file){
    var hdr=document.createElement('div');
    hdr.className='fn-file-hdr';
    hdr.textContent=file;
    items.appendChild(hdr);
    groups[file].forEach(function(n){
      var div=document.createElement('div');
      div.className='fn-item'+(n.data.id===currentFrontendFn?' fn-selected':'');
      div.textContent=n.data.label;
      div.title=n.data.id;
      (function(id){div.onclick=function(){if(currentView==='frontendFn'){window.selectJsFnGraph(id);}else{window.selectJsFn(id);}};})(n.data.id);
      items.appendChild(div);
    });
  });
}
window.selectFn=function(id){
  var nodeMap={};
  methodNodes.forEach(function(n){nodeMap[n.data.id]=n;});
  var relEdges=methodEdges
    .filter(function(e){return e.data.source===id||e.data.target===id;})
    .map(function(e){return {data:Object.assign({},e.data,{edgeDir:e.data.target===id?'in':'out'})};});
  var neighborIds=new Set([id]);
  relEdges.forEach(function(e){neighborIds.add(e.data.source);neighborIds.add(e.data.target);});
  var subNodes=[];
  neighborIds.forEach(function(nid){if(nodeMap[nid])subNodes.push(nodeMap[nid]);});
  initCy(buildEls(subNodes,relEdges));
  buildFnList(document.getElementById('fn-q').value);
  var node=nodeMap[id];
  if(!node)return;
  var d=node.data;
  var callerEdges=relEdges.filter(function(e){return e.data.edgeDir==='in';});
  var calleeEdges=relEdges.filter(function(e){return e.data.edgeDir==='out';});
  var idParts=id.split('::'),cls=idParts.length>1?idParts[0]:'';
  document.getElementById('ptitle').textContent=d.label;
  var body=document.getElementById('pbody');
  body.innerHTML=(cls?'<span style="color:#64748b;font-size:10px">'+cls+'</span><br>':'')
    +'Layer: <b style="color:#e2e8f0">'+(d.layer||'&mdash;')+'</b><br>'
    +'<code>'+id+'</code><br>'
    +'<span style="color:#64748b">\u2190 '+callerEdges.length+' in \u00a0\u2192 '+calleeEdges.length+' out</span>';
  function makeSection(edges,dir){
    if(!edges.length)return;
    var sec=document.createElement('div');
    sec.className='conn-section';
    var hdr=document.createElement('div');
    hdr.className='conn-header '+(dir==='in'?'conn-in-hdr':'conn-out-hdr');
    hdr.textContent=(dir==='in'?'\u2190 Callers':'\u2192 Callees')+' ('+edges.length+')';
    sec.appendChild(hdr);
    var scroll=document.createElement('div');
    scroll.className='conns';
    edges.forEach(function(e){
      var nid=dir==='in'?e.data.source:e.data.target;
      var n=nodeMap[nid];
      var lbl=n?n.data.label:nid;
      var nCls=n?n.data.id.split('::')[0]:'';
      var row=document.createElement('div');
      row.className='conn '+(dir==='in'?'conn-in':'conn-out');
      row.innerHTML='&bull; '+lbl+(nCls&&nCls!==lbl?'<span class="fn-cls"> ('+nCls+')</span>':'');
      row.title=nid;
      (function(fnid){row.onclick=function(){window.selectFn(fnid);};})(nid);
      scroll.appendChild(row);
    });
    sec.appendChild(scroll);
    body.appendChild(sec);
  }
  makeSection(callerEdges,'in');
  makeSection(calleeEdges,'out');
  document.getElementById('panel').style.display='block';
};
window.selectJsFn=function(id){
  currentFrontendFn=id;
  var nodeMap={};
  methodNodes.forEach(function(n){nodeMap[n.data.id]=n;});
  var hop1=methodEdges.filter(function(e){return e.data.source===id;});
  var hop1Route=hop1.filter(function(e){return e.data.edgeType==='js-call';});
  var hop1JsFn=hop1.filter(function(e){return e.data.edgeType==='js-fn-call';});
  var routeIds=new Set();hop1Route.forEach(function(e){routeIds.add(e.data.target);});
  var hop2=methodEdges.filter(function(e){return routeIds.has(e.data.source);});
  var subIds=new Set([id]);
  hop1.forEach(function(e){subIds.add(e.data.source);subIds.add(e.data.target);});
  hop2.forEach(function(e){subIds.add(e.data.source);subIds.add(e.data.target);});
  var subNodes=[];subIds.forEach(function(nid){if(nodeMap[nid])subNodes.push(nodeMap[nid]);});
  initCy(buildEls(subNodes,hop1.concat(hop2)));
  buildJsFnList(document.getElementById('fn-q').value);
  var node=nodeMap[id];if(!node)return;
  var d=node.data;
  var idParts=id.split('::'),file=idParts.length>=2?idParts[1]:'';
  document.getElementById('ptitle').textContent=d.label;
  var body=document.getElementById('pbody');
  body.innerHTML=(file?'<span style="color:#64748b;font-size:10px">'+file+'</span><br>':'')
    +'Layer: <b style="color:#84cc16">JS Frontend</b><br>'
    +'<code>'+id+'</code><br>'
    +'<span style="color:#64748b">→ '+hop1Route.length+' API call(s)'+(hop1JsFn.length?' &middot; '+hop1JsFn.length+' fn call(s)':'')+'</span>';
  function makeJsSection(edges,title,color,clickFn){
    if(!edges.length)return;
    var sec=document.createElement('div');sec.className='conn-section';
    var hdr=document.createElement('div');hdr.className='conn-header';
    hdr.style.color=color;hdr.textContent=title+' ('+edges.length+')';
    sec.appendChild(hdr);
    var scroll=document.createElement('div');scroll.className='conns';
    edges.forEach(function(e){
      var targetId=e.data.target;
      var tn=nodeMap[targetId];
      var row=document.createElement('div');row.className='conn';
      row.style.color=color==='#a78bfa'?'#c4b5fd':color==='#0d9488'?'#5eead4':'#bfdbfe';
      row.innerHTML='&bull; '+(tn?tn.data.label:targetId);
      row.title=e.data.label;
      if(clickFn){(function(fnid){row.onclick=function(){clickFn(fnid);};})(targetId);}
      scroll.appendChild(row);
    });sec.appendChild(scroll);body.appendChild(sec);
  }
  makeJsSection(hop1Route,'→ API Calls','#a78bfa',null);
  makeJsSection(hop1JsFn,'→ Calls Functions','#0d9488',function(fnid){window.selectJsFn(fnid);});
  makeJsSection(hop2,'→ Controllers','#60a5fa',function(fnid){show('function');window.selectFn(fnid);});
  document.getElementById('panel').style.display='block';
};
window.selectJsFnGraph=function(id){
  currentFrontendFn=id;
  var nodeMap={};
  methodNodes.forEach(function(n){nodeMap[n.data.id]=n;});
  var relEdges=methodEdges.filter(function(e){
    return(e.data.source===id||e.data.target===id)&&e.data.edgeType==='js-fn-call';
  }).map(function(e){
    return{data:Object.assign({},e.data,{edgeDir:e.data.target===id?'in':'out'})};
  });
  var subIds=new Set([id]);
  relEdges.forEach(function(e){subIds.add(e.data.source);subIds.add(e.data.target);});
  var subNodes=[];subIds.forEach(function(nid){if(nodeMap[nid])subNodes.push(nodeMap[nid]);});
  initCy(buildEls(subNodes,relEdges));
  buildJsFnList(document.getElementById('fn-q').value);
  var node=nodeMap[id];if(!node)return;
  var d=node.data;
  var idParts=id.split('::'),file=idParts.length>=2?idParts[1]:'';
  document.getElementById('ptitle').textContent=d.label;
  var body=document.getElementById('pbody');
  var callerEdges=relEdges.filter(function(e){return e.data.edgeDir==='in';});
  var calleeEdges=relEdges.filter(function(e){return e.data.edgeDir==='out';});
  body.innerHTML=(file?'<span style="color:#64748b;font-size:10px">'+file+'</span><br>':'')
    +'Layer: <b style="color:#84cc16">JS</b><br>'
    +'<code>'+id+'</code><br>'
    +'<span style="color:#64748b">\u2190 '+callerEdges.length+' used by \u00a0\u2192 '+calleeEdges.length+' imports</span>';
  function makeSection(edges,title,color,dir){
    if(!edges.length)return;
    var sec=document.createElement('div');sec.className='conn-section';
    var hdr=document.createElement('div');hdr.className='conn-header';
    hdr.style.color=color;hdr.textContent=title+' ('+edges.length+')';
    sec.appendChild(hdr);
    var scroll=document.createElement('div');scroll.className='conns';
    edges.forEach(function(e){
      var nid=dir==='in'?e.data.source:e.data.target;
      var n=nodeMap[nid];
      var row=document.createElement('div');row.className='conn';
      row.style.color=color==='#94a3b8'?'#cbd5e1':'#5eead4';
      row.innerHTML='\u2022 '+(n?n.data.label:nid);
      row.title=nid;
      (function(fnid){row.onclick=function(){window.selectJsFnGraph(fnid);};})(nid);
      scroll.appendChild(row);
    });
    sec.appendChild(scroll);body.appendChild(sec);
  }
  makeSection(callerEdges,'\u2190 Used by','#94a3b8','in');
  makeSection(calleeEdges,'\u2192 Calls','#0d9488','out');
  document.getElementById('panel').style.display='block';
};
window.show=function(m){
  currentView=m;
  document.getElementById('bFrontend').classList.toggle('on',m==='frontend');
  document.getElementById('bFrontendFn').classList.toggle('on',m==='frontendFn');
  document.getElementById('bFrontendFnList').classList.toggle('on',m==='frontendFnList');
  document.getElementById('bClass').classList.toggle('on',m==='class');
  document.getElementById('bMethod').classList.toggle('on',m==='method');
  document.getElementById('bFn').classList.toggle('on',m==='function');

  var fnList=document.getElementById('fn-list');
  var legend=document.getElementById('legend');
  var fnHdr=document.getElementById('fn-list-header');
  if(m==='frontend'){
    legend.style.display='none';
    fnList.style.display='block';
    fnHdr.textContent='Frontend Calls';
    currentFrontendFn=null;
    buildJsFnList('');
    if(cy){cy.destroy();cy=null;}
    document.getElementById('stats').textContent='';
    document.getElementById('panel').style.display='none';
  }else if(m==='frontendFn'){
    legend.style.display='none';
    fnList.style.display='block';
    fnHdr.textContent='Frontend Functions';
    currentFrontendFn=null;
    buildJsFnList('');
    if(cy){cy.destroy();cy=null;}
    document.getElementById('stats').textContent='';
    document.getElementById('panel').style.display='none';
  }else if(m==='frontendFnList'){
    fnList.style.display='none';
    legend.style.display='block';
    var jsNodes=methodNodes.filter(function(n){return n.data.layer==='JS';});
    var jsFnCallEdges=methodEdges.filter(function(e){return e.data.edgeType==='js-fn-call';});
    initCy(buildEls(jsNodes,jsFnCallEdges));
    var cnt=jsNodes.length;
    var eCnt=jsFnCallEdges.length;
    document.getElementById('stats').textContent=cnt+' nodes, '+eCnt+' edges';
  }else if(m==='function'){
    legend.style.display='none';
    fnList.style.display='block';
    fnHdr.textContent='Functions';
    currentFn=null;
    buildFnList('');
    if(cy){cy.destroy();cy=null;}
    document.getElementById('stats').textContent='';
    document.getElementById('panel').style.display='none';
  }else{
    fnList.style.display='none';
    legend.style.display='block';
    document.getElementById('panel').style.display='none';
    if(m==='class'){
      initCy(buildEls(classNodes,classEdges));
    }else{
      var phpNodes=methodNodes.filter(function(n){return n.data.layer!=='JS';});
      var phpEdges=methodEdges.filter(function(e){return e.data.edgeType!=='js-fn-call';});
      initCy(buildEls(phpNodes,phpEdges));
    }
  }
};
window.doSearch=function(q){
  if(!cy)return;
  cy.elements().removeClass('lo hi');
  if(!q)return;
  var ql=q.toLowerCase();
  var hit=cy.nodes(':visible').filter(function(n){return n.data('label').toLowerCase().indexOf(ql)!==-1;});
  if(hit.length){
    cy.elements().addClass('lo');
    hit.removeClass('lo').addClass('hi');
    hit.connectedEdges().removeClass('lo');
    if(hit.length===1)cy.animate({fit:{eles:hit.neighborhood().add(hit),padding:80},duration:400});
  }
};
document.getElementById('q').addEventListener('keydown',function(e){if(e.key==='Escape'){this.value='';window.doSearch('');}});
window.rescan=function(){
  var btn=document.getElementById('bRescan');
  btn.disabled=true;btn.textContent='Scanning...';
  fetch('/rescan',{method:'POST'})
    .then(function(r){return r.json().then(function(d){
      if(r.ok&&d.success){
        var fnq=document.getElementById('fn-q');
        sessionStorage.setItem('restoreView',currentView);
        if(currentFn)sessionStorage.setItem('restoreFn',currentFn);
        if(fnq&&fnq.value)sessionStorage.setItem('restoreFnQ',fnq.value);
        if(currentFrontendFn){if(currentView==='frontendFn'){sessionStorage.setItem('restoreFrontendFnGraph',currentFrontendFn);}else{sessionStorage.setItem('restoreFrontendFn',currentFrontendFn);}}
        window.location.reload();
      }
      else{alert('Scan failed:\n'+(d.message||'Unknown error'));}
    });})
    .catch(function(){alert('Cannot connect to server.\nUse ./serve.sh instead of opening file directly.');})
    .finally(function(){btn.disabled=false;btn.textContent='↻ Re-scan';});
};
if(window.location.protocol==='file:'){
  var rb=document.getElementById('bRescan');
  if(rb){rb.disabled=true;rb.title='Requires ./serve.sh';}
}
(function restoreState(){
  var savedView=sessionStorage.getItem('restoreView')||'function';
  var fn=sessionStorage.getItem('restoreFn');
  var q=sessionStorage.getItem('restoreFnQ');
  var jsFn=sessionStorage.getItem('restoreFrontendFn');
  var jsFnGraph=sessionStorage.getItem('restoreFrontendFnGraph');
  sessionStorage.removeItem('restoreView');
  sessionStorage.removeItem('restoreFn');
  sessionStorage.removeItem('restoreFnQ');
  sessionStorage.removeItem('restoreFrontendFn');
  sessionStorage.removeItem('restoreFrontendFnGraph');
  if(jsFnGraph){
    show('frontendFn');
    window.selectJsFnGraph(jsFnGraph);
  }else if(jsFn){
    show('frontend');
    window.selectJsFn(jsFn);
  }else if(fn){
    show('function');
    var fnq=document.getElementById('fn-q');
    if(q&&fnq){fnq.value=q;buildFnList(q);}
    window.selectFn(fn);
  }else{
    show(savedView);
  }
})();
})();
JSEOF;
        return str_replace(
            ['__COLORS__', '__CN__', '__CE__', '__MN__', '__ME__'],
            [$colorsJson, $cnJson, $ceJson, $mnJson, $meJson],
            $tpl
        );
    }

    private static function build(
        string $projectName, string $generatedAt,
        string $cnJson, string $ceJson,
        string $mnJson, string $meJson, string $colorsJson
    ): string {
        $js = self::makeJs($colorsJson, $cnJson, $ceJson, $mnJson, $meJson);
        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Call Graph &middot; {$projectName}</title>
<script src="https://cdnjs.cloudflare.com/ajax/libs/cytoscape/3.30.2/cytoscape.min.js"></script>
<style>
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;background:#0f172a;color:#f1f5f9}
#hdr{padding:10px 16px;background:#1e293b;border-bottom:1px solid #334155;display:flex;align-items:center;gap:12px}
#hdr h1{font-size:15px;font-weight:700;color:#f87171}
#hdr .meta{font-size:11px;color:#64748b;margin-left:auto}
#bar{padding:6px 12px;background:#1e293b;border-bottom:1px solid #334155;display:flex;gap:5px;align-items:center;flex-wrap:wrap}
button{padding:4px 10px;border:1px solid #334155;background:#0f172a;color:#cbd5e1;border-radius:4px;cursor:pointer;font-size:12px;font-family:inherit}
button.on{background:#dc2626;border-color:#dc2626;color:#fff}
button:hover:not(.on){background:#1e293b}
input[type=text]{padding:4px 9px;border:1px solid #334155;background:#0f172a;color:#f1f5f9;border-radius:4px;font-size:12px;width:200px;outline:none}
input[type=text]:focus{border-color:#3b82f6}
.sep{color:#334155;padding:0 2px}
#cy{width:100%;height:calc(100vh - 88px)}
#panel{position:fixed;bottom:14px;right:14px;background:#1e293b;border:1px solid #334155;border-radius:8px;padding:12px 14px;width:270px;font-size:12px;display:none;z-index:20;box-shadow:0 4px 20px rgba(0,0,0,.5)}
#panel h3{color:#f87171;margin-bottom:8px;font-size:13px;padding-right:18px;word-break:break-word}
.pclose{position:absolute;top:10px;right:12px;cursor:pointer;color:#64748b;font-size:15px}
#panel p{line-height:1.7;color:#94a3b8}
#panel code{color:#7dd3fc;font-size:11px;word-break:break-all}
#panel .conns{margin-top:8px;border-top:1px solid #334155;padding-top:8px;max-height:100px;overflow-y:auto}
#panel .conn{color:#e2e8f0;padding:2px 6px;border-radius:3px;cursor:pointer;margin-bottom:3px}
#panel .conn:hover{background:#334155}
.conn-section{margin-top:8px;border-top:1px solid #334155;padding-top:6px}
.conn-header{font-size:10px;font-weight:700;margin-bottom:3px;text-transform:uppercase;letter-spacing:.5px}
.conn-in-hdr{color:#56B4E9}.conn-out-hdr{color:#E69F00}
.conn-in{color:#bfdbfe}.conn-out{color:#fde68a}
#legend{position:fixed;top:96px;left:12px;background:#1e293b;border:1px solid #334155;border-radius:8px;padding:10px 12px;font-size:11px;z-index:20}
#legend h4{color:#64748b;margin-bottom:7px;font-size:10px;text-transform:uppercase;letter-spacing:.6px}
.lrow{display:flex;align-items:center;margin-bottom:4px;color:#cbd5e1;cursor:pointer;padding:1px 3px;border-radius:3px}
.lrow:hover{background:#334155}.lrow.muted{opacity:.3}
.dot{display:inline-block;width:9px;height:9px;border-radius:2px;margin-right:6px}
#fn-list{position:fixed;top:96px;left:12px;background:#1e293b;border:1px solid #334155;border-radius:8px;padding:10px 12px;font-size:11px;z-index:20;display:none;width:200px}
#fn-list h4{color:#64748b;margin-bottom:6px;font-size:10px;text-transform:uppercase;letter-spacing:.6px}
#fn-list input{width:100%;padding:3px 7px;border:1px solid #334155;background:#0f172a;color:#f1f5f9;border-radius:4px;font-size:11px;outline:none;margin-bottom:6px}
#fn-list input:focus{border-color:#3b82f6}
#fn-items{max-height:calc(100vh - 200px);overflow-y:auto}
.fn-item{padding:2px 5px;border-radius:3px;cursor:pointer;color:#cbd5e1;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;margin-bottom:1px}
.fn-item:hover{background:#334155}
.fn-selected{background:#1e3a5f;color:#93c5fd}
.fn-cls{color:#475569;font-size:10px}
.fn-file-hdr{color:#475569;font-size:9px;text-transform:uppercase;letter-spacing:.5px;padding:2px 5px;margin-top:6px;border-top:1px solid #1e293b;}
.fn-file-hdr:first-child{margin-top:0;border-top:none;}
#stats{font-size:11px;color:#64748b;margin-left:4px}
button:disabled{opacity:.4;cursor:not-allowed}
button:disabled:hover{background:#0f172a}
</style>
</head>
<body>
<div id="hdr">
  <h1>&#11042; {$projectName}</h1>
  <span class="meta">Generated: {$generatedAt}</span>
</div>
<div id="bar">
  <button id="bFrontend" onclick="show('frontend')">Frontend View</button>
  <button id="bFrontendFn" onclick="show('frontendFn')">Frontend Fn View</button>
  <button id="bFrontendFnList" onclick="show('frontendFnList')">Frontend Fn List</button>
  <button id="bFn" class="on" onclick="show('function')">Function View</button>
  <button id="bClass" onclick="show('class')">Class View</button>
  <button id="bMethod" onclick="show('method')">Method View</button>
  <span class="sep">|</span>
  <button onclick="reLayout()">Re-layout</button>
  <button onclick="fitGraph()">Fit</button>
  <button onclick="zoomIn()">+</button>
  <button onclick="zoomOut()">-</button>
  <span class="sep">|</span>
  <input type="text" id="q" placeholder="Search node..." oninput="doSearch(this.value)">
  <span id="stats"></span>
  <span class="sep">|</span>
  <button id="bRescan" onclick="rescan()">&#8635; Re-scan</button>
</div>
<div id="cy"></div>
<div id="panel">
  <span class="pclose" onclick="this.parentElement.style.display='none'">&#x2715;</span>
  <h3 id="ptitle"></h3><p id="pbody"></p>
</div>
<div id="legend"><h4>Layers (click to toggle)</h4></div>
<div id="fn-list"><h4 id="fn-list-header">Functions</h4><input type="text" id="fn-q" placeholder="Filter&hellip;" oninput="filterFnList(this.value)"><div id="fn-items"></div></div>
<script>{$js}</script>
</body>
</html>
HTML;
    }
}
