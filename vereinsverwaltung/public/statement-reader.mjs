import {lines,table,csv,camt,mt940} from './statement-parsers.mjs';

const asset=file=>new URL('./vendor/statements/'+file,import.meta.url).href;
const decode=bytes=>{
 try{return new TextDecoder('utf-8',{fatal:true}).decode(bytes);}
 catch{return new TextDecoder('windows-1252').decode(bytes);}
};

async function workbook(file){
 const worker=new Worker(new URL('./statement-sheet.mjs',import.meta.url),{type:'module'});
 let timeout;
 try{
  return await new Promise((resolve,reject)=>{
   timeout=setTimeout(()=>reject(Error('Tabelle zu groß oder nicht lesbar.')),20000);
   worker.onerror=()=>reject(Error('Excel-Leser nicht verfügbar. Bitte CSV verwenden.'));
   worker.onmessage=({data})=>data.error?reject(Error(data.error)):resolve(data.sheets);
   worker.postMessage(file);
  });
 }finally{clearTimeout(timeout);worker.terminate();}
}

function pdfText(content){
 const rows=[];
 const items=content.items.filter(i=>i.str?.trim()).sort((a,b)=>b.transform[5]-a.transform[5]);
 for(const item of items){
  let row=rows.at(-1);
  if(!row||Math.abs(row.y-item.transform[5])>2.5){row={y:item.transform[5],items:[]};rows.push(row);}
  row.items.push(item);
 }
 return rows.map(row=>row.items.sort((a,b)=>a.transform[4]-b.transform[4]).map(item=>item.str).join(' ')).join('\n');
}

export async function readStatements(files,year,report,add){
 let worker=null,pages=0;
 async function recognize(image){
  report('Fotoerkennung läuft auf diesem Gerät …');
  if(!worker){
   const {default:ocr}=await import('./vendor/statements/ocr.js');
   worker=await new Promise((resolve,reject)=>{
    const timer=setTimeout(()=>reject(Error('Fotoerkennung nicht verfügbar.')),60000);
    ocr.createWorker('deu',1,{workerBlobURL:false,cacheMethod:'none',
     workerPath:asset('worker.js'),corePath:asset('core.js'),langPath:asset(''),errorHandler:()=>reject(Error('Fotoerkennung fehlgeschlagen.'))})
     .then(resolve,reject).finally(()=>clearTimeout(timer));
   });
   await worker.setParameters({tessedit_pageseg_mode:'6',preserve_interword_spaces:'1'});
  }
  return (await worker.recognize(image)).data.text;
 }
 try{
  for(const file of files){
   const ext=file.name.split('.').pop().toLowerCase();
   report('Lese '+file.name+' …');
   if(['xls','xlsx','ods'].includes(ext)){
    for(const sheet of await workbook(file)){
     add(file.name+' · '+sheet.name,table(sheet.matrix,year),sheet.matrix.map(row=>row.join(' | ')).join('\n'));
    }
   }else if(ext==='pdf'){
    const pdf=await import('./vendor/pdfjs/build/pdf.min.mjs');
    pdf.GlobalWorkerOptions.workerSrc=new URL('./vendor/pdfjs/build/pdf.worker.min.mjs',import.meta.url).href;
    const task=pdf.getDocument({data:await file.arrayBuffer(),isEvalSupported:false,enableXfa:false,useWasm:false,maxImageSize:24000000});
    try{
     const doc=await task.promise;
     if(pages+doc.numPages>50)throw Error('Bitte maximal 50 Seiten auf einmal auswählen.');
     for(let n=1;n<=doc.numPages;n++){
      pages++;
      const page=await doc.getPage(n);
      const label=file.name+' · S. '+n;
      report(label);
      let raw=pdfText(await page.getTextContent());
      let rows=lines(raw,year);
      if(!rows.some(row=>row.amount)){
       const base=page.getViewport({scale:1});
       const viewport=page.getViewport({scale:Math.min(3,3000/Math.max(base.width,base.height))});
       const image=document.createElement('canvas');
       image.width=viewport.width;image.height=viewport.height;
       await page.render({canvasContext:image.getContext('2d'),viewport}).promise;
       const scanned=await recognize(image);
       image.width=image.height=0;
       if(!rows.length||lines(scanned,year).some(row=>row.amount)){raw=scanned;rows=lines(raw,year);}
      }
      add(label,rows,raw);
      page.cleanup();
     }
    }finally{await task.destroy();}
   }else if(['jpg','jpeg','png','webp'].includes(ext)){
    const bitmap=await createImageBitmap(file);
    const scale=Math.min(1,3300/Math.max(bitmap.width,bitmap.height));
    const canvas=document.createElement('canvas');
    canvas.width=bitmap.width*scale;canvas.height=bitmap.height*scale;
    const ctx=canvas.getContext('2d');
    ctx.fillStyle='white';ctx.fillRect(0,0,canvas.width,canvas.height);
    ctx.drawImage(bitmap,0,0,canvas.width,canvas.height);bitmap.close();
    const text=await recognize(canvas);
    canvas.width=canvas.height=0;
    add(file.name,lines(text,year),text);
   }else if(['csv','tsv','txt','sta','mt940','xml','camt'].includes(ext)){
    const raw=decode(await file.arrayBuffer());
    if(raw.length>2000000)throw Error('Textdatei zu groß.');
    const rows=raw.trim().startsWith('<')?camt(raw):/^:61:/m.test(raw)?mt940(raw):table(csv(raw),year);
    add(file.name,rows.length?rows:lines(raw,year),raw);
   }else throw Error('Dateityp nicht unterstützt. Bitte als PDF, JPG oder CSV exportieren.');
  }
 }finally{if(worker)await worker.terminate();}
}
