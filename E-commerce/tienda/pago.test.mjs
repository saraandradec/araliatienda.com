import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {runInNewContext} from 'node:vm';

test('un rechazo sustituye el formulario dentro del mismo diálogo del pedido',async()=>{
  const listeners={};
  const frame={};
  const status={};
  const dialog={
    open:false,
    showModal(){this.open=true;},
    querySelector:key=>key==='iframe'?frame:status,
    addEventListener(){}
  };
  const button={dataset:{pago:'https://checkout.wompi.co/p/?reference=primero',intento:'0'},
    addEventListener:(key,fn)=>listeners[key]=fn};
  const next={dataset:{pago:'https://checkout.wompi.co/p/?reference=segundo',intento:'1'},textContent:'Reintentar pago con Wompi'};
  let order={status:'Reservado',attempt:1},reloads=0;
  runInNewContext(readFileSync(new URL('./pago.js',import.meta.url),'utf8'),{
    URL,document:{querySelector:key=>key==='[data-pago]'?button:dialog},
    window:{addEventListener:(key,fn)=>listeners[key]=fn},
    location:{pathname:'/pedidos/10',reload:()=>reloads++},
    fetch:async()=>({ok:true,json:async()=>order,text:async()=>''}),
    DOMParser:class{parseFromString(){return {querySelector:()=>next};}},
    setTimeout:()=>0,clearTimeout:()=>{}
  });
  listeners.click();
  assert.equal(dialog.open,true);
  assert.equal(frame.src,'/pago-widget#reference=primero');
  listeners.focus();
  await new Promise(resolve=>setImmediate(resolve));
  assert.equal(dialog.open,true);
  assert.equal(frame.src,'/pago-widget#reference=segundo');
  assert.equal(reloads,0);
  order={status:'Pagado',attempt:1};listeners.focus();
  await new Promise(resolve=>setImmediate(resolve));
  assert.equal(reloads,1);
});
