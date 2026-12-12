(function(){
var f=document.querySelector('[data-fna-poll]');if(!f)return;
var wrap=f.querySelector('[data-fna-questions]'),tpl=f.querySelector('[data-fna-qtpl]');
function sync(){var r=f.querySelector('[data-fna-polltype]:checked')||f.querySelector('input[name=type][type=hidden]');f.classList.toggle('is-quiz',!!r&&r.value==='quiz');}
f.addEventListener('change',function(e){if(e.target.matches('[data-fna-polltype]'))sync();});sync();
var n=wrap.children.length+100;
f.addEventListener('click',function(e){
var b=e.target.closest('button');if(!b)return;
if(b.hasAttribute('data-fna-addq')){var d=document.createElement('div');d.innerHTML=tpl.innerHTML.split('__Q__').join(String(n++));wrap.appendChild(d.firstElementChild);}
else if(b.hasAttribute('data-fna-delq')){if(wrap.children.length>1)b.closest('.fna-pollq').remove();}
else if(b.hasAttribute('data-fna-addopt')){var q=b.closest('.fna-pollq'),list=q.querySelector('[data-opts]');if(list.children.length>=10)return;var first=list.firstElementChild.cloneNode(true),k=Date.now()%100000;first.querySelectorAll('input').forEach(function(i){i.name=i.name.replace(/\[options\]\[[^\]]+\]/,'[options]['+k+']');if(i.type==='text')i.value='';if(i.type==='radio'){i.value=String(k);i.checked=false;}});list.appendChild(first);}
else if(b.hasAttribute('data-fna-delopt')){var l=b.closest('[data-opts]');if(l.children.length>2)b.closest('.fna-pollq__opt').remove();}
});
})();
