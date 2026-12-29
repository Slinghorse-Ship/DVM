// No browser-side timers in contexts where JavaScript is disabled.
// No submission or retry here. Leave actionability checks to the original click.
import {setTimeout as delay} from 'node:timers/promises';
export async function waitForLoginLayout(button,timeout=2000){
 const limit=performance.now()+timeout;
 let last,stable=0;
 while(performance.now()<limit){
  const box=await button.boundingBox({timeout:Math.max(1,limit-performance.now())});
  if(box && last && box.x===last.x && box.y===last.y && box.width===last.width && box.height===last.height){
   if(++stable===3)return;
  }else stable=0;
  last=box;
  await delay(24);
 }
 throw new Error('Timeout waiting for stable login layout');
}
