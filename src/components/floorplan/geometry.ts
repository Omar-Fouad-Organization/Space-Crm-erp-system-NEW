export interface DrawingRect {x:number;y:number;width:number;height:number}
export interface DrawingBounds {width:number;height:number}
export interface BoothPlacement extends DrawingRect {booth_id:number}
export interface ProtectedArea extends DrawingRect {label:string}
export const LEGACY_BOUNDS:DrawingBounds={width:1000,height:600};
export const MIN_DRAWING_SIZE=10;
export const MAX_DRAWING_SIZE=1000;
export function intersects(a:DrawingRect,b:DrawingRect):boolean {
  return a.x < b.x+b.width && a.x+a.width > b.x && a.y < b.y+b.height && a.y+a.height > b.y;
}
export function validRect(rect:DrawingRect,bounds:DrawingBounds=LEGACY_BOUNDS,maxSize=MAX_DRAWING_SIZE):boolean {
  return ['x','y','width','height'].every(k=>Number.isFinite(rect[k])&&Number.isInteger(rect[k]))
    && rect.x>=0 && rect.y>=0 && rect.width>=MIN_DRAWING_SIZE && rect.height>=MIN_DRAWING_SIZE
    && rect.width<=maxSize && rect.height<=maxSize
    && rect.x+rect.width<=bounds.width && rect.y+rect.height<=bounds.height;
}
export function snap(value:number,step=10):number {return Math.round(value/Math.max(1,step))*Math.max(1,step);}
export function moveRect(rect:DrawingRect,x:number,y:number,step=10,bounds:DrawingBounds=LEGACY_BOUNDS):DrawingRect {
  return {...rect,x:Math.max(0,Math.min(bounds.width-rect.width,snap(x,step))),y:Math.max(0,Math.min(bounds.height-rect.height,snap(y,step)))};
}
export function rotateRect(rect:DrawingRect,bounds:DrawingBounds=LEGACY_BOUNDS):DrawingRect {
  const rotated={x:Math.round(rect.x+(rect.width-rect.height)/2),y:Math.round(rect.y+(rect.height-rect.width)/2),width:rect.height,height:rect.width};
  return moveRect(rotated,rotated.x,rotated.y,1,bounds);
}
export function conflictingBooths(placements:BoothPlacement[],keepouts:ProtectedArea[]):Set<number> {
  const conflicts=new Set<number>();
  for(let i=0;i<placements.length;i++){
    for(let j=i+1;j<placements.length;j++)if(intersects(placements[i],placements[j])){conflicts.add(placements[i].booth_id);conflicts.add(placements[j].booth_id);}
    if(keepouts.some(area=>intersects(placements[i],area)))conflicts.add(placements[i].booth_id);
  }
  return conflicts;
}
export function freePosition(width:number,height:number,placements:BoothPlacement[],keepouts:ProtectedArea[],bounds:DrawingBounds=LEGACY_BOUNDS):DrawingRect|null {
  for(let y=0;y+height<=bounds.height;y+=10)for(let x=0;x+width<=bounds.width;x+=10){const candidate={x,y,width,height};if(!placements.some(p=>intersects(candidate,p))&&!keepouts.some(p=>intersects(candidate,p)))return candidate;}
  return null;
}
/** Coordinates after SVG viewBox conversion, independent of responsive screen pixels. */
export function drawingPoint(point:{x:number;y:number},pan:{x:number;y:number},zoom:number):{x:number;y:number} {
  return {x:(point.x-pan.x)/zoom,y:(point.y-pan.y)/zoom};
}
