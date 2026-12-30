(function(){
  'use strict';
  var node=document.getElementById('environment-indicator');
  if(node){
    var host=window.location.hostname.toLowerCase();
    var labels={'apiv1.staffroomng.com':'Viewing APIV1 · development and authorized testing','api.staffroomng.com':'Viewing API · production host'};
    if(labels[host])node.textContent=labels[host];
    else node.textContent='Viewing documentation · select the intended environment';
  }
  function selectText(el){
    var sel=window.getSelection();if(!sel)return false;
    var range=document.createRange();range.selectNodeContents(el);sel.removeAllRanges();sel.addRange(range);
    try{return document.execCommand('copy');}catch(e){return false;}
  }
  var buttons=document.querySelectorAll('[data-copy]');
  for(var i=0;i<buttons.length;i++){
    buttons[i].addEventListener('click',function(){
      var btn=this;
      var pre=document.getElementById(btn.getAttribute('data-copy'));
      if(!pre)return;
      var finish=function(ok){btn.textContent=ok?'Copied':'Select and copy';window.setTimeout(function(){btn.textContent='Copy';},1800);};
      if(navigator.clipboard&&navigator.clipboard.writeText){
        navigator.clipboard.writeText(pre.textContent).then(function(){finish(true);},function(){finish(selectText(pre));});
      }else finish(selectText(pre));
    });
  }
  var input=document.getElementById('endpoint-search');
  var wrap=document.getElementById('endpoint-search-wrap');
  var groups=document.querySelectorAll('[data-endpoint-group]');
  var count=document.getElementById('endpoint-count');
  var empty=document.getElementById('no-endpoints');
  if(input&&wrap){
    wrap.hidden=false;
    function filter(){
      var term=input.value.toLowerCase().trim();var visible=0;
      for(var j=0;j<groups.length;j++){
        var rows=groups[j].querySelectorAll('[data-endpoint]');var shown=0;
        for(var k=0;k<rows.length;k++){var matched=rows[k].textContent.toLowerCase().indexOf(term)!==-1;rows[k].hidden=!matched;if(matched){shown++;visible++;}}
        groups[j].hidden=shown===0;
      }
      count.textContent=visible+' endpoints';
      empty.hidden=visible!==0;
    }
    input.addEventListener('input',filter);filter();
  }
}());
