import{A as e,Ar as t,At as g,Bi as _,Di as i,Ei as a,Et as o,Fr as s,Ft as c,Ii as l,It as u,Jr as d,Kr as f,L,Li as m,Mi as h,Mr as n,Nr as r,Nt as v,Oi as y,Pr as b,Qr as x,R as S,Ri as C,Sn as w,Sr as T,St as E,Ti as D,Ur as O,Vi as k,Vr as A,Xr as j,Xt as M,Yr as N,Yt as P,Zr as F,_i as I,an as p,d as ee,dn as R,ei as z,fi as te,gi as B,gn as V,ht as ne,i as re,jr as H,kt as ie,l as U,li as W,mi as ae,mn as G,mt as oe,o as K,oi as Y,pn as J,q,qr as se,qt as ce,ri as X,s as Z,si as le,ti as Q,tt as ue,ui as $,un as de,ut as et,vi as tt,wn as nt,yn as rt}from"./index-B_yldjwq.js";import{_ as it,i as at,n as ot,r as st,t as ct}from"./Add-pyw3WNtC.js";import{t as lt}from"./_plugin-vue_export-helper-BDNMzG2s.js";var ut=oe(`.v-x-scroll`,{overflow:`auto`,scrollbarWidth:`none`},[oe(`&::-webkit-scrollbar`,{width:0,height:0})]),dt=X({name:`XScroll`,props:{disabled:Boolean,onScroll:Function},setup(){let e=h(null),t=V();return ut.mount({id:`vueuc/x-scroll`,head:!0,anchorMetaName:ne,ssr:t}),Object.assign({selfRef:e,handleWheel:function(e){e.currentTarget.offsetWidth<e.currentTarget.scrollWidth&&e.deltaY!==0&&(e.currentTarget.scrollLeft+=e.deltaY+e.deltaX,e.preventDefault())}},{scrollTo(...t){var n;(n=e.value)==null||n.scrollTo(...t)}})},render(){return Y(`div`,{ref:`selfRef`,onScroll:this.onScroll,onWheel:this.disabled?void 0:this.handleWheel,class:`v-x-scroll`},this.$slots)}}),en=X({name:`ChevronLeft`,render(){return(()=>{let e=de(`dfe229c2639b2082`);return e[0]||=N(`svg`,{viewBox:`0 0 16 16`,fill:`none`,xmlns:`http://www.w3.org/2000/svg`},[N(`path`,{d:`M10.3536 3.14645C10.5488 3.34171 10.5488 3.65829 10.3536 3.85355L6.20711 8L10.3536 12.1464C10.5488 12.3417 10.5488 12.6583 10.3536 12.8536C10.1583 13.0488 9.84171 13.0488 9.64645 12.8536L5.14645 8.35355C4.95118 8.15829 4.95118 7.84171 5.14645 7.64645L9.64645 3.14645C9.84171 2.95118 10.1583 2.95118 10.3536 3.14645Z`,fill:`currentColor`})],-1)})()}}),tn=w(`n-tabs`),nn={tab:[String,Number,Object,Function],name:{type:[String,Number],required:!0},disabled:Boolean,displayDirective:{type:String,default:`if`},closable:{type:Boolean,default:void 0},tabProps:Object,label:[String,Number,Object,Function]};X({__TAB_PANE__:!0,name:`TabPane`,alias:[`TabPanel`],props:nn,slots:Object,setup(e){let t=le(tn,null);return t||nt(`tab-pane`,"`n-tab-pane` must be placed inside `n-tabs`."),{style:t.paneStyleRef,class:t.paneClassRef,mergedClsPrefix:t.mergedClsPrefixRef}},render(){return B(),x(`div`,{class:R([`${this.mergedClsPrefix}-tab-pane`,this.class]),style:_(this.style)},[G(()=>this.$slots.default?.())],6)}});var rn=[`data-name`,`data-disabled`],an={internalLeftPadded:Boolean,internalAddable:Boolean,internalCreatedByPane:Boolean,...e(nn,[`displayDirective`])},on=X({__TAB__:!0,inheritAttrs:!1,name:`Tab`,props:an,setup(e){let{mergedClsPrefixRef:t,valueRef:n,typeRef:r,closableRef:i,tabStyleRef:a,addTabStyleRef:o,tabClassRef:s,addTabClassRef:c,tabChangeIdRef:l,onBeforeLeaveRef:u,triggerRef:f,handleAdd:L,activateTab:m,handleClose:h}=le(tn);return{trigger:f,mergedClosable:d(()=>{if(e.internalAddable)return!1;let{closable:t}=e;return t===void 0?i.value:t}),style:a,addStyle:o,tabClass:s,addTabClass:c,clsPrefix:t,value:n,type:r,handleClose(t){t.stopPropagation(),e.disabled||h(e.name)},activateTab(){if(e.disabled)return;if(e.internalAddable){L();return}let{name:t}=e,r=++l.id;if(t!==n.value){let{value:i}=u;i?Promise.resolve(i(e.name,n.value)).then(e=>{e&&l.id===r&&m(t)}):m(t)}}}},render(){let{internalAddable:e,clsPrefix:t,name:n,disabled:r,label:i,tab:a,value:o,mergedClosable:s,trigger:c,$slots:{default:l}}=this,u=i??a;return B(),x(`div`,{class:R(`${t}-tabs-tab-wrapper`)},[this.internalLeftPadded?(B(),x(`div`,{key:0,class:R(`${t}-tabs-tab-pad`)},null,2)):G(()=>null),(B(),x(`div`,W({key:n,"data-name":n,"data-disabled":r?!0:void 0},W({class:[`${t}-tabs-tab`,o===n&&`${t}-tabs-tab--active`,r&&`${t}-tabs-tab--disabled`,s&&`${t}-tabs-tab--closable`,e&&`${t}-tabs-tab--addable`,e?this.addTabClass:this.tabClass],onClick:c===`click`?this.activateTab:void 0,onMouseenter:c===`hover`?this.activateTab:void 0,style:e?this.addStyle:this.style},this.internalCreatedByPane?this.tabProps||{}:this.$attrs)),[N(`span`,{class:R(`${t}-tabs-tab__label`)},[e?(B(),x(f,{key:0},[N(`div`,{class:R(`${t}-tabs-tab__height-placeholder`)},`\xA0`,2),(B(),j(ce,{clsPrefix:t},{default:()=>(B(),j(ct))},1032,[`clsPrefix`]))],64)):(B(),x(f,{key:1},[l?(B(),x(f,{key:0},[G(()=>l())],64)):(B(),x(f,{key:1},[typeof u==`object`?(B(),x(f,{key:0},[G(()=>u)],64)):(B(),x(f,{key:1},[G(()=>q(u??n))],64))],64))],64))],2),s&&this.type===`card`?(B(),j(ue,{key:0,clsPrefix:t,class:R(`${t}-tabs-tab__close`),onClick:this.handleClose,disabled:r},null,8,[`clsPrefix`,`class`,`onClick`,`disabled`])):G(()=>null)],16,rn))],2)}}),sn=H(`tabs`,`
 box-sizing: border-box;
 width: 100%;
 display: flex;
 flex-direction: column;
 transition:
 background-color .3s var(--n-bezier),
 border-color .3s var(--n-bezier);
`,[t(`&.transition-disabled`,[H(`tabs-tab`,`
 transition: none !important;
 `),H(`tabs-nav-scroll-content`,`
 transition: none !important;
 `),H(`tabs-tab-pad`,`
 transition: none !important;
 `)]),r(`segment-type`,[H(`tabs-rail`,[t(`&.transition-disabled`,[H(`tabs-capsule`,`
 transition: none;
 `)])])]),r(`top`,[H(`tab-pane`,`
 padding: var(--n-pane-padding-top) var(--n-pane-padding-right) var(--n-pane-padding-bottom) var(--n-pane-padding-left);
 `)]),r(`left`,[H(`tab-pane`,`
 padding: var(--n-pane-padding-right) var(--n-pane-padding-bottom) var(--n-pane-padding-left) var(--n-pane-padding-top);
 `)]),r(`left, right`,`
 flex-direction: row;
 `,[H(`tabs-bar`,`
 width: 2px;
 right: 0;
 transition:
 top .2s var(--n-bezier),
 max-height .2s var(--n-bezier),
 background-color .3s var(--n-bezier);
 `),H(`tabs-tab`,`
 padding: var(--n-tab-padding-vertical); 
 `)]),r(`right`,`
 flex-direction: row-reverse;
 `,[H(`tab-pane`,`
 padding: var(--n-pane-padding-left) var(--n-pane-padding-top) var(--n-pane-padding-right) var(--n-pane-padding-bottom);
 `),H(`tabs-bar`,`
 left: 0;
 `)]),r(`bottom`,`
 flex-direction: column-reverse;
 justify-content: flex-end;
 `,[H(`tab-pane`,`
 padding: var(--n-pane-padding-bottom) var(--n-pane-padding-right) var(--n-pane-padding-top) var(--n-pane-padding-left);
 `),H(`tabs-bar`,`
 top: 0;
 `)]),H(`tabs-rail`,`
 position: relative;
 padding: 3px;
 border-radius: var(--n-tab-border-radius);
 width: 100%;
 background-color: var(--n-color-segment);
 transition: background-color .3s var(--n-bezier);
 display: flex;
 align-items: center;
 `,[H(`tabs-capsule`,`
 border-radius: var(--n-tab-border-radius);
 position: absolute;
 left: 0;
 top: 0;
 pointer-events: none;
 background-color: var(--n-tab-color-segment);
 box-shadow: 0 1px 3px 0 rgba(0, 0, 0, .08);
 transition: transform 0.3s var(--n-bezier);
 `),H(`tabs-tab-wrapper`,`
 flex-basis: 0;
 flex-grow: 1;
 display: flex;
 align-items: center;
 justify-content: center;
 `,[H(`tabs-tab`,`
 overflow: hidden;
 border-radius: var(--n-tab-border-radius);
 width: 100%;
 display: flex;
 align-items: center;
 justify-content: center;
 `,[r(`active`,`
 font-weight: var(--n-font-weight-strong);
 color: var(--n-tab-text-color-active);
 `),t(`&:hover`,`
 color: var(--n-tab-text-color-hover);
 `)])])]),r(`flex`,[H(`tabs-nav`,`
 width: 100%;
 position: relative;
 `,[H(`tabs-wrapper`,`
 width: 100%;
 `,[H(`tabs-tab`,`
 margin-right: 0;
 `)])])]),H(`tabs-nav`,`
 box-sizing: border-box;
 line-height: 1.5;
 display: flex;
 transition: border-color .3s var(--n-bezier);
 `,[n(`prefix, suffix`,`
 display: flex;
 align-items: center;
 `),n(`prefix`,`padding-right: 16px;`),n(`suffix`,`padding-left: 16px;`)]),r(`top, bottom`,[t(`>`,[H(`tabs-nav`,[H(`tabs-nav-scroll-wrapper`,[t(`&::before`,`
 top: 0;
 bottom: 0;
 left: 0;
 width: 20px;
 `),t(`&::after`,`
 top: 0;
 bottom: 0;
 right: 0;
 width: 20px;
 `),r(`shadow-start`,[t(`&::before`,`
 box-shadow: inset 10px 0 8px -8px rgba(0, 0, 0, .12);
 `)]),r(`shadow-end`,[t(`&::after`,`
 box-shadow: inset -10px 0 8px -8px rgba(0, 0, 0, .12);
 `)])])])])]),r(`left, right`,[H(`tabs-nav-scroll-content`,`
 flex-direction: column;
 `),t(`>`,[H(`tabs-nav`,[H(`tabs-nav-scroll-wrapper`,[t(`&::before`,`
 top: 0;
 left: 0;
 right: 0;
 height: 20px;
 `),t(`&::after`,`
 bottom: 0;
 left: 0;
 right: 0;
 height: 20px;
 `),r(`shadow-start`,[t(`&::before`,`
 box-shadow: inset 0 10px 8px -8px rgba(0, 0, 0, .12);
 `)]),r(`shadow-end`,[t(`&::after`,`
 box-shadow: inset 0 -10px 8px -8px rgba(0, 0, 0, .12);
 `)])])])])]),H(`tabs-nav-scroll-wrapper`,`
 flex: 1;
 position: relative;
 overflow: hidden;
 `,[H(`tabs-nav-y-scroll`,`
 height: 100%;
 width: 100%;
 overflow-y: auto; 
 scrollbar-width: none;
 `,[t(`&::-webkit-scrollbar, &::-webkit-scrollbar-track-piece, &::-webkit-scrollbar-thumb`,`
 width: 0;
 height: 0;
 display: none;
 `)]),t(`&::before, &::after`,`
 transition: box-shadow .3s var(--n-bezier);
 pointer-events: none;
 content: "";
 position: absolute;
 z-index: 1;
 `),t(`&.transition-disabled`,[t(`&::before, &::after`,`
 transition: none;
 `)])]),H(`tabs-nav-scroll-content`,`
 display: flex;
 position: relative;
 min-width: 100%;
 min-height: 100%;
 width: fit-content;
 box-sizing: border-box;
 `),H(`tabs-wrapper`,`
 display: inline-flex;
 flex-wrap: nowrap;
 position: relative;
 `),H(`tabs-tab-wrapper`,`
 display: flex;
 flex-wrap: nowrap;
 flex-shrink: 0;
 flex-grow: 0;
 `),H(`tabs-tab`,`
 cursor: pointer;
 white-space: nowrap;
 flex-wrap: nowrap;
 display: inline-flex;
 align-items: center;
 color: var(--n-tab-text-color);
 font-size: var(--n-tab-font-size);
 background-clip: padding-box;
 padding: var(--n-tab-padding);
 transition:
 box-shadow .3s var(--n-bezier),
 color .3s var(--n-bezier),
 background-color .3s var(--n-bezier),
 border-color .3s var(--n-bezier);
 `,[r(`disabled`,{cursor:`not-allowed`}),n(`close`,`
 margin-inline-start: 6px;
 transition:
 background-color .3s var(--n-bezier),
 color .3s var(--n-bezier);
 `),n(`label`,`
 display: flex;
 align-items: center;
 z-index: 1;
 `)]),H(`tabs-bar`,`
 position: absolute;
 bottom: 0;
 height: 2px;
 border-radius: 1px;
 background-color: var(--n-bar-color);
 transition:
 left .2s var(--n-bezier),
 max-width .2s var(--n-bezier),
 opacity .3s var(--n-bezier),
 background-color .3s var(--n-bezier);
 `,[t(`&.transition-disabled`,`
 transition: none;
 `),r(`disabled`,`
 background-color: var(--n-tab-text-color-disabled)
 `)]),H(`tabs-pane-wrapper`,`
 position: relative;
 overflow: hidden;
 transition: max-height .2s var(--n-bezier);
 `),H(`tab-pane`,`
 color: var(--n-pane-text-color);
 width: 100%;
 transition:
 color .3s var(--n-bezier),
 background-color .3s var(--n-bezier),
 opacity .2s var(--n-bezier);
 left: 0;
 right: 0;
 top: 0;
 `,[t(`&.next-transition-leave-active, &.prev-transition-leave-active, &.next-transition-enter-active, &.prev-transition-enter-active`,`
 transition:
 color .3s var(--n-bezier),
 background-color .3s var(--n-bezier),
 transform .2s var(--n-bezier),
 opacity .2s var(--n-bezier);
 `),t(`&.next-transition-leave-active, &.prev-transition-leave-active`,`
 position: absolute;
 `),t(`&.next-transition-enter-from, &.prev-transition-leave-to`,`
 transform: translateX(32px);
 opacity: 0;
 `),t(`&.next-transition-leave-to, &.prev-transition-enter-from`,`
 transform: translateX(-32px);
 opacity: 0;
 `),t(`&.next-transition-leave-from, &.next-transition-enter-to, &.prev-transition-leave-from, &.prev-transition-enter-to`,`
 transform: translateX(0);
 opacity: 1;
 `)]),H(`tabs-tab-pad`,`
 box-sizing: border-box;
 width: var(--n-tab-gap);
 flex-grow: 0;
 flex-shrink: 0;
 `),r(`line-type, bar-type`,[H(`tabs-tab`,`
 font-weight: var(--n-tab-font-weight);
 box-sizing: border-box;
 vertical-align: bottom;
 `,[t(`&:hover`,{color:`var(--n-tab-text-color-hover)`}),r(`active`,`
 color: var(--n-tab-text-color-active);
 font-weight: var(--n-tab-font-weight-active);
 `),r(`disabled`,{color:`var(--n-tab-text-color-disabled)`})])]),H(`tabs-nav`,[n(`prefix, suffix`,`
 border-color: var(--n-tab-border-color);
 `),H(`tabs-nav-scroll-content`,`
 border-color: var(--n-tab-border-color);
 `),r(`line-type`,[r(`top`,[n(`prefix, suffix`,`
 border-bottom: 1px solid var(--n-tab-border-color);
 `),H(`tabs-nav-scroll-content`,`
 border-bottom: 1px solid var(--n-tab-border-color);
 `),H(`tabs-bar`,`
 bottom: -1px;
 `)]),r(`left`,[n(`prefix, suffix`,`
 border-right: 1px solid var(--n-tab-border-color);
 `),H(`tabs-nav-scroll-content`,`
 border-right: 1px solid var(--n-tab-border-color);
 `),H(`tabs-bar`,`
 right: -1px;
 `)]),r(`right`,[n(`prefix, suffix`,`
 border-left: 1px solid var(--n-tab-border-color);
 `),H(`tabs-nav-scroll-content`,`
 border-left: 1px solid var(--n-tab-border-color);
 `),H(`tabs-bar`,`
 left: -1px;
 `)]),r(`bottom`,[n(`prefix, suffix`,`
 border-top: 1px solid var(--n-tab-border-color);
 `),H(`tabs-nav-scroll-content`,`
 border-top: 1px solid var(--n-tab-border-color);
 `),H(`tabs-bar`,`
 top: -1px;
 `)]),n(`prefix, suffix`,`
 transition: border-color .3s var(--n-bezier);
 `),H(`tabs-nav-scroll-content`,`
 transition: border-color .3s var(--n-bezier);
 `),H(`tabs-bar`,`
 border-radius: 0;
 `)]),r(`card-type`,[n(`prefix, suffix`,`
 transition: border-color .3s var(--n-bezier);
 `),H(`tabs-pad`,`
 flex-grow: 1;
 transition: border-color .3s var(--n-bezier);
 `),H(`tabs-tab-pad`,`
 transition: border-color .3s var(--n-bezier);
 `),H(`tabs-tab`,`
 font-weight: var(--n-tab-font-weight);
 border: 1px solid var(--n-tab-border-color);
 background-color: var(--n-tab-color);
 box-sizing: border-box;
 position: relative;
 vertical-align: bottom;
 display: flex;
 justify-content: space-between;
 font-size: var(--n-tab-font-size);
 color: var(--n-tab-text-color);
 `,[r(`addable`,`
 padding-left: 8px;
 padding-right: 8px;
 font-size: 16px;
 justify-content: center;
 `,[n(`height-placeholder`,`
 width: 0;
 font-size: var(--n-tab-font-size);
 `),b(`disabled`,[t(`&:hover`,`
 color: var(--n-tab-text-color-hover);
 `)])]),r(`closable`,`padding-inline-end: 8px;`),r(`active`,`
 background-color: #0000;
 font-weight: var(--n-tab-font-weight-active);
 color: var(--n-tab-text-color-active);
 `),r(`disabled`,`color: var(--n-tab-text-color-disabled);`)])]),r(`left, right`,`
 flex-direction: column; 
 `,[n(`prefix, suffix`,`
 padding: var(--n-tab-padding-vertical);
 `),H(`tabs-wrapper`,`
 flex-direction: column;
 `),H(`tabs-tab-wrapper`,`
 flex-direction: column;
 `,[H(`tabs-tab-pad`,`
 height: var(--n-tab-gap-vertical);
 width: 100%;
 `)])]),r(`top`,[r(`card-type`,[H(`tabs-scroll-padding`,`border-bottom: 1px solid var(--n-tab-border-color);`),n(`prefix, suffix`,`
 border-bottom: 1px solid var(--n-tab-border-color);
 `),H(`tabs-tab`,`
 border-top-left-radius: var(--n-tab-border-radius);
 border-top-right-radius: var(--n-tab-border-radius);
 `,[r(`active`,`
 border-bottom: 1px solid #0000;
 `)]),H(`tabs-tab-pad`,`
 border-bottom: 1px solid var(--n-tab-border-color);
 `),H(`tabs-pad`,`
 border-bottom: 1px solid var(--n-tab-border-color);
 `)])]),r(`left`,[r(`card-type`,[H(`tabs-scroll-padding`,`border-right: 1px solid var(--n-tab-border-color);`),n(`prefix, suffix`,`
 border-right: 1px solid var(--n-tab-border-color);
 `),H(`tabs-tab`,`
 border-top-left-radius: var(--n-tab-border-radius);
 border-bottom-left-radius: var(--n-tab-border-radius);
 `,[r(`active`,`
 border-right: 1px solid #0000;
 `)]),H(`tabs-tab-pad`,`
 border-right: 1px solid var(--n-tab-border-color);
 `),H(`tabs-pad`,`
 border-right: 1px solid var(--n-tab-border-color);
 `)])]),r(`right`,[r(`card-type`,[H(`tabs-scroll-padding`,`border-left: 1px solid var(--n-tab-border-color);`),n(`prefix, suffix`,`
 border-left: 1px solid var(--n-tab-border-color);
 `),H(`tabs-tab`,`
 border-top-right-radius: var(--n-tab-border-radius);
 border-bottom-right-radius: var(--n-tab-border-radius);
 `,[r(`active`,`
 border-left: 1px solid #0000;
 `)]),H(`tabs-tab-pad`,`
 border-left: 1px solid var(--n-tab-border-color);
 `),H(`tabs-pad`,`
 border-left: 1px solid var(--n-tab-border-color);
 `)])]),r(`bottom`,[r(`card-type`,[H(`tabs-scroll-padding`,`border-top: 1px solid var(--n-tab-border-color);`),n(`prefix, suffix`,`
 border-top: 1px solid var(--n-tab-border-color);
 `),H(`tabs-tab`,`
 border-bottom-left-radius: var(--n-tab-border-radius);
 border-bottom-right-radius: var(--n-tab-border-radius);
 `,[r(`active`,`
 border-top: 1px solid #0000;
 `)]),H(`tabs-tab-pad`,`
 border-top: 1px solid var(--n-tab-border-color);
 `),H(`tabs-pad`,`
 border-top: 1px solid var(--n-tab-border-color);
 `)])])]),H(`tabs-scroll-button`,[r(`start`,`
 padding-left: 10px;
 padding-right: 6px;
 `),r(`end`,`
 padding-right: 10px;
 padding-left: 6px;
 `),r(`up`,`
 padding-bottom: 10px;
 `),r(`down`,`
 padding-top: 10px;
 `)])]),cn=X({name:`TabsButton`,props:{type:{type:String,default:`next`},mergedClsPrefix:{type:String,required:!0},vertical:Boolean,disabled:Boolean,rtl:Boolean,theme:Object,themeOverrides:Object,onClick:Function},setup(e){return{handleClick:()=>{e.disabled||e.onClick?.(e.type)}}},render(){let{mergedClsPrefix:e,disabled:t,type:n,vertical:r,rtl:i,theme:a,themeOverrides:o,handleClick:s}=this,c=n===`next`,l=r?c:i?!c:c;return B(),j(S,{text:!0,disabled:t,size:`small`,theme:a,themeOverrides:o,onClick:s,class:R([`${e}-tabs-scroll-button`,!r&&n===`prev`&&`${e}-tabs-scroll-button--start`,!r&&n===`next`&&`${e}-tabs-scroll-button--end`,r&&n===`prev`&&`${e}-tabs-scroll-button--up`,r&&n===`next`&&`${e}-tabs-scroll-button--down`])},{icon:()=>(B(),j(ce,{clsPrefix:e,style:_(r?{transform:`rotate(90deg)`}:void 0)},{default:()=>l?(B(),j(L,{key:1})):(B(),j(en,{key:2}))},1032,[`clsPrefix`,`style`]))},1032,[`disabled`,`theme`,`themeOverrides`,`onClick`,`class`])}}),ln=function(e,t,n){var r=!0,i=!0;if(typeof e!=`function`)throw TypeError(`Expected a function`);return T(n)&&(r=`leading`in n?!!n.leading:r,i=`trailing`in n?!!n.trailing:i),it(e,t,{leading:r,maxWait:t,trailing:i})},un={...P.props,value:[String,Number],defaultValue:[String,Number],trigger:{type:String,default:`click`},type:{type:String,default:`bar`},closable:Boolean,justifyContent:String,size:String,placement:{type:String,default:`top`},tabStyle:[String,Object],tabClass:String,addTabStyle:[String,Object],addTabClass:String,barWidth:Number,paneClass:String,paneStyle:[String,Object],paneWrapperClass:String,paneWrapperStyle:[String,Object],addable:[Boolean,Object],tabsPadding:{type:Number,default:0},animated:Boolean,onBeforeLeave:Function,onAdd:Function,"onUpdate:value":[Function,Array],onUpdateValue:[Function,Array],onClose:[Function,Array],labelSize:String,activeName:[String,Number],onActiveNameChange:[Function,Array],showScrollButton:Boolean,centerActiveTab:Boolean},dn=X({name:`Tabs`,props:un,slots:Object,setup(e,{slots:t}){let{mergedClsPrefixRef:n,inlineThemeDisabled:r,mergedComponentPropsRef:i,mergedRtlRef:o}=rt(e),f=E(`Tabs`,o,n),L=d(()=>{let{placement:t}=e;return t===`start`?f?.value?`right`:`left`:t===`end`?f?.value?`left`:`right`:t}),m=P(`Tabs`,`-tabs`,sn,ee,e,n),_=h(null),y=h(null),b=h(null),x=h(null),S=h(null),C=h(null),w=h(null),T=h(!0),O=h(!0),k=v(e,[`labelSize`,`size`]),A=d(()=>k.value?k.value:i?.value?.Tabs?.size||`medium`),j=v(e,[`activeName`,`value`]),N=h(j.value??e.defaultValue??(t.default?ie(t.default())[0]?.props?.name:null)),F=c(j,N),R={id:0},z=d(()=>{if(e.justifyContent&&e.type!==`card`)return{display:`flex`,justifyContent:e.justifyContent}});D(F,()=>{R.id=0,V(),$(()=>{re()})});function te(){let{value:e}=F;return e===null?null:_.value?.querySelector(`[data-name="${e}"]`)}function B(e){let{value:t}=b;if(t)for(let n of e)t.style[n]=``}function V(){if(e.type===`card`)return;let t=te();t?function(t){if(e.type===`card`)return;let{value:r}=b;if(!r)return;let i=r.style.opacity===`0`;if(t){let a=`${n.value}-tabs-bar--disabled`,{barWidth:o}=e,s=L.value;if(t.dataset.disabled===`true`?r.classList.add(a):r.classList.remove(a),[`top`,`bottom`].includes(s)){if(B([`top`,`maxHeight`,`height`]),typeof o==`number`&&t.offsetWidth>=o){let e=Math.floor((t.offsetWidth-o)/2)+t.offsetLeft;r.style.left=`${e}px`,r.style.maxWidth=`${o}px`}else r.style.left=`${t.offsetLeft}px`,r.style.maxWidth=`${t.offsetWidth}px`;r.style.width=`8192px`,i&&(r.style.transition=`none`),r.offsetWidth,i&&(r.style.transition=``,r.style.opacity=`1`)}else{if(B([`left`,`maxWidth`,`width`]),typeof o==`number`&&t.offsetHeight>=o){let e=Math.floor((t.offsetHeight-o)/2)+t.offsetTop;r.style.top=`${e}px`,r.style.maxHeight=`${o}px`}else r.style.top=`${t.offsetTop}px`,r.style.maxHeight=`${t.offsetHeight}px`;r.style.height=`8192px`,i&&(r.style.transition=`none`),r.offsetHeight,i&&(r.style.transition=``,r.style.opacity=`1`)}}}(t):function(){if(e.type===`card`)return;let{value:t}=b;t&&(t.style.opacity=`0`)}()}function ne(e,t,n,r){let i=e.getBoundingClientRect(),a=t.getBoundingClientRect(),o=n?`left`:`top`,s=n?`right`:`bottom`,c=0;r?c=(a[o]+a[s])/2-(i[o]+i[s])/2:a[o]<i[o]?c=a[o]-i[o]:a[s]>i[s]&&(c=a[s]-i[s]),c!==0&&e.scrollBy({[o]:c,behavior:`smooth`})}function re(){let t=[`top`,`bottom`].includes(L.value),n=te();if(n){if(t){let r=C.value?.$el;if(!r)return;ne(r,n,t,e.centerActiveTab)}else{let{value:r}=w;if(!r)return;ne(r,n,t,e.centerActiveTab)}}}let H=h(null),U=0,W=null,G={value:[]},oe=h(`next`),K=!0;function Y(){let{value:e}=b;if(!e)return;K&&=!1;let t=`transition-disabled`;e.classList.add(t),V(),e.classList.remove(t)}let J=h(null);function q({transitionDisabled:e}){let t=_.value;if(!t)return;e&&t.classList.add(`transition-disabled`);let n=te();n&&J.value&&(J.value.style.width=`${n.offsetWidth}px`,J.value.style.height=`${n.offsetHeight}px`,J.value.style.transform=`translate(${n.offsetLeft}px, ${n.offsetTop}px)`,e&&J.value.offsetWidth),e&&t.classList.remove(`transition-disabled`)}D([F],()=>{e.type===`segment`&&$(()=>{q({transitionDisabled:!1})})}),ae(()=>{e.type===`segment`&&q({transitionDisabled:!0})});let se=0,ce=ln(function(t){if(t.contentRect.width===0&&t.contentRect.height===0||se===t.contentRect.width)return;se=t.contentRect.width;let{type:n}=e;(n===`line`||n===`bar`)&&(K||e.justifyContent?.startsWith(`space`))&&Y(),n!==`segment`&&de(ue())},64);function X(){let{type:t}=e;t===`line`||t===`bar`?Y():t===`segment`&&q({transitionDisabled:!0})}D([()=>e.justifyContent,()=>e.size],()=>{$(()=>{(e.type===`line`||e.type===`bar`)&&Y()})}),D([L,()=>f?.value],()=>{$(()=>{X(),de(ue(),{instantly:!0})})}),D(()=>e.type,()=>{$(()=>{let e=y.value;e&&(e.classList.add(`transition-disabled`),X(),e.offsetWidth,e.classList.remove(`transition-disabled`))})});let Z=h(!1),le=ln(function(e){let{target:t,contentRect:{width:n,height:r}}=e,i=t.parentElement.parentElement.offsetWidth,a=t.parentElement.parentElement.offsetHeight,o=L.value;if(!Z.value)o===`top`||o===`bottom`?i<n&&(Z.value=!0):a<r&&(Z.value=!0);else{let{value:e}=S;if(!e)return;o===`top`||o===`bottom`?i-n>e.$el.offsetWidth&&(Z.value=!1):a-r>e.$el.offsetHeight&&(Z.value=!1)}de(C.value?.$el||null)},64),Q=h(!1);function ue(){let e=L.value;return(e===`top`||e===`bottom`?C.value?.$el:w.value)||null}function de(e,t={instantly:!1}){if(!e)return;let n=t.instantly?x.value:null;n&&n.classList.add(`transition-disabled`);let r=L.value;if(r===`top`||r===`bottom`){let{scrollLeft:t,scrollWidth:n,offsetWidth:r}=e,i=Math.abs(t);T.value=i<=1,O.value=i+r>=n-1,Q.value=r<n-1}else{let{scrollTop:t,scrollHeight:n,offsetHeight:r}=e;T.value=t<=1,O.value=t+r>=n-1,Q.value=r<n-1}n&&(n.offsetWidth,n.classList.remove(`transition-disabled`))}let et=ln(e=>{de(e.target)},64);I(tn,{triggerRef:l(e,`trigger`),tabStyleRef:l(e,`tabStyle`),tabClassRef:l(e,`tabClass`),addTabStyleRef:l(e,`addTabStyle`),addTabClassRef:l(e,`addTabClass`),paneClassRef:l(e,`paneClass`),paneStyleRef:l(e,`paneStyle`),mergedClsPrefixRef:n,typeRef:l(e,`type`),closableRef:l(e,`closable`),valueRef:F,tabChangeIdRef:R,onBeforeLeaveRef:l(e,`onBeforeLeave`),activateTab:function(t){let n=F.value,r=`next`;for(let e of G.value){if(e===n)break;if(e===t){r=`prev`;break}}oe.value=r,function(t){let{onActiveNameChange:n,onUpdateValue:r,"onUpdate:value":i}=e;n&&g(n,t),r&&g(r,t),i&&g(i,t),N.value=t}(t)},handleClose:function(t){let{onClose:n}=e;n&&g(n,t)},handleAdd:function(){let{onAdd:t}=e;t&&t()}}),u(()=>{V(),re()}),a(()=>{let{value:e}=x;if(!e)return;let{value:t}=n,r=`${t}-tabs-nav-scroll-wrapper--shadow-start`,i=`${t}-tabs-nav-scroll-wrapper--shadow-end`;T.value?e.classList.remove(r):e.classList.add(r),O.value?e.classList.remove(i):e.classList.add(i)});let tt={syncBarPosition:()=>{V()},scrollToCurrentTab:()=>{re()}},nt=()=>{q({transitionDisabled:!0})},it=d(()=>{let{value:t}=A,{type:n}=e,r=`${t}${{card:`Card`,bar:`Bar`,line:`Line`,segment:`Segment`}[n]}`,{self:{barColor:i,closeIconColor:a,closeIconColorHover:o,closeIconColorPressed:c,tabColor:l,tabBorderColor:u,paneTextColor:d,tabFontWeight:f,tabBorderRadius:L,tabFontWeightActive:h,colorSegment:g,fontWeightStrong:_,tabColorSegment:v,closeSize:y,closeIconSize:b,closeColorHover:x,closeColorPressed:S,closeBorderRadius:C,[s(`panePadding`,t)]:w,[s(`tabPadding`,r)]:T,[s(`tabPaddingVertical`,r)]:E,[s(`tabGap`,r)]:D,[s(`tabGap`,`${r}Vertical`)]:O,[s(`tabTextColor`,n)]:k,[s(`tabTextColorActive`,n)]:j,[s(`tabTextColorHover`,n)]:M,[s(`tabTextColorDisabled`,n)]:N,[s(`tabFontSize`,t)]:P},common:{cubicBezierEaseInOut:F}}=m.value;return{"--n-bezier":F,"--n-color-segment":g,"--n-bar-color":i,"--n-tab-font-size":P,"--n-tab-text-color":k,"--n-tab-text-color-active":j,"--n-tab-text-color-disabled":N,"--n-tab-text-color-hover":M,"--n-pane-text-color":d,"--n-tab-border-color":u,"--n-tab-border-radius":L,"--n-close-size":y,"--n-close-icon-size":b,"--n-close-color-hover":x,"--n-close-color-pressed":S,"--n-close-border-radius":C,"--n-close-icon-color":a,"--n-close-icon-color-hover":o,"--n-close-icon-color-pressed":c,"--n-tab-color":l,"--n-tab-font-weight":f,"--n-tab-font-weight-active":h,"--n-tab-padding":T,"--n-tab-padding-vertical":E,"--n-tab-gap":D,"--n-tab-gap-vertical":O,"--n-pane-padding-left":p(w,`left`),"--n-pane-padding-right":p(w,`right`),"--n-pane-padding-top":p(w,`top`),"--n-pane-padding-bottom":p(w,`bottom`),"--n-font-weight-strong":_,"--n-tab-color-segment":v}}),at=r?M(`tabs`,d(()=>`${A.value[0]}${e.type[0]}`),it,e):void 0;return{mergedClsPrefix:n,mergedValue:F,renderedNames:new Set,segmentCapsuleElRef:J,tabsPaneWrapperRef:H,tabsElRef:_,selfElRef:y,barElRef:b,addTabInstRef:S,xScrollInstRef:C,scrollWrapperElRef:x,addTabFixed:Z,tabWrapperStyle:z,handleNavResize:ce,mergedSize:A,handleScroll:et,handleTabsResize:le,cssVars:r?void 0:it,themeClass:at?.themeClass,animationDirection:oe,renderNameListRef:G,yScrollElRef:w,handleSegmentResize:nt,onAnimationBeforeLeave:function(e){let t=H.value;if(t){U=e.getBoundingClientRect().height;let n=`${U}px`,r=()=>{t.style.height=n,t.style.maxHeight=n};W?(r(),W(),W=null):W=r}},onAnimationEnter:function(e){let t=H.value;if(t){let n=e.getBoundingClientRect().height,r=()=>{document.body.offsetHeight,t.style.maxHeight=`${n}px`,t.style.height=`${Math.max(U,n)}px`};W?(W(),W=null,r()):W=r}},onAnimationAfterEnter:function(){let t=H.value;if(t){t.style.maxHeight=``,t.style.height=``;let{paneWrapperStyle:n}=e;if(typeof n==`string`)t.style.cssText=n;else if(n){let{maxHeight:e,height:r}=n;e!==void 0&&(t.style.maxHeight=e),r!==void 0&&(t.style.height=r)}}},onRender:at?.onRender,startReachedRef:T,endReachedRef:O,isOverflow:Q,handleButtonClick:function(e){if([`top`,`bottom`].includes(L.value)){let{value:t}=C;if(!t)return;let n=t.$el;if(!n)return;let r=n.offsetWidth,i=!!f?.value,a=e===`next`?r:-r;n.scrollBy({left:i?-a:a,behavior:`smooth`})}else{let{value:t}=w;if(!t)return;let n=t.offsetHeight,r=e===`next`?t.scrollTop+n:t.scrollTop-n;t.scrollTo({top:r,left:0,behavior:`smooth`})}},mergedTheme:m,rtlEnabled:f,mergedPlacement:L,...tt}},render(){let{mergedClsPrefix:e,type:t,mergedPlacement:n,addTabFixed:r,addable:i,mergedSize:a,renderNameListRef:s,onRender:c,paneWrapperClass:l,paneWrapperStyle:u,startReachedRef:d,endReachedRef:L,isOverflow:m,showScrollButton:h,handleButtonClick:g,mergedTheme:v,rtlEnabled:y,$slots:{default:b,prefix:S,suffix:C}}=this;c?.();let w=b?ie(b()).filter(e=>e.type.__TAB_PANE__===!0):[],T=b?ie(b()).filter(e=>e.type.__TAB__===!0):[],E=!T.length,D=t===`card`,O=t===`segment`,k=!D&&!O&&this.justifyContent;s.value=[];let A=()=>{let t=(B(),x(`div`,{style:_(this.tabWrapperStyle),class:R(`${e}-tabs-wrapper`)},[k?G(()=>null):(B(),x(`div`,{key:1,class:R(`${e}-tabs-scroll-padding`),style:_(n===`top`||n===`bottom`?{width:`${this.tabsPadding}px`}:{height:`${this.tabsPadding}px`})},null,6)),E?(B(),x(f,{key:2},[G(()=>w.map((e,t)=>(s.value.push(e.props.name),rr((B(),j(on,W(e.props,{internalCreatedByPane:!0,internalLeftPadded:t!==0&&(!k||k===`center`||k===`start`||k===`end`)}),J(e.children?{default:e.children.tab}:void 0),1040,[`internalLeftPadded`]))))))],64)):(B(),x(f,{key:3},[G(()=>T.map((e,t)=>(s.value.push(e.props.name),rr(t!==0&&!k?nr(e):e))))],64)),!r&&i&&D?(B(),x(f,{key:4},[G(()=>tr(i,(E?w.length:T.length)!==0))],64)):G(()=>null),k?G(()=>null):(B(),x(`div`,{key:7,class:R(`${e}-tabs-scroll-padding`),style:_({width:`${this.tabsPadding}px`})},null,6)),D?G(()=>null):(B(),x(`div`,{key:9,ref:`barElRef`,class:R(`${e}-tabs-bar`)},null,2))],6));return B(),x(`div`,{ref:`tabsElRef`,class:R(`${e}-tabs-nav-scroll-content`)},[D&&i?(B(),j(et,{key:0,onResize:this.handleTabsResize},{default:()=>t},1032,[`onResize`])):(B(),x(f,{key:1},[G(()=>t)],64)),D?(B(),x(`div`,{key:2,class:R(`${e}-tabs-pad`)},null,2)):G(()=>null)],2)},M=O?`top`:n;return B(),x(`div`,{ref:`selfElRef`,class:R([`${e}-tabs`,this.themeClass,`${e}-tabs--${t}-type`,`${e}-tabs--${a}-size`,k&&`${e}-tabs--flex`,`${e}-tabs--${M}`,y&&`${e}-tabs--rtl`]),style:_(this.cssVars)},[N(`div`,{class:R([`${e}-tabs-nav--${t}-type`,`${e}-tabs-nav--${M}`,`${e}-tabs-nav`])},[G(()=>o(S,t=>t&&(B(),x(`div`,{class:R(`${e}-tabs-nav__prefix`)},[G(()=>t)],2)))),O?(B(),j(et,{key:0,onResize:this.handleSegmentResize},{default:()=>(B(),x(`div`,{class:R(`${e}-tabs-rail`),ref:`tabsElRef`},[N(`div`,{class:R(`${e}-tabs-capsule`),ref:`segmentCapsuleElRef`},[N(`div`,{class:R(`${e}-tabs-wrapper`)},[N(`div`,{class:R(`${e}-tabs-tab`)},null,2)],2)],2),E?(B(),x(f,{key:0},[G(()=>w.map((e,t)=>(s.value.push(e.props.name),B(),j(on,W(e.props,{internalCreatedByPane:!0,internalLeftPadded:t!==0}),J(e.children?{default:e.children.tab}:void 0),1040,[`internalLeftPadded`]))))],64)):(B(),x(f,{key:1},[G(()=>T.map((e,t)=>(s.value.push(e.props.name),t===0?e:nr(e))))],64))],2))},1032,[`onResize`])):(B(),x(f,{key:1},[G(()=>h&&m&&(B(),j(cn,{mergedClsPrefix:e,type:`prev`,vertical:M===`left`||M===`right`,disabled:d,rtl:!!y,theme:v.peers.Button,themeOverrides:v.peerOverrides.Button,onClick:g},null,8,[`mergedClsPrefix`,`vertical`,`disabled`,`rtl`,`theme`,`themeOverrides`,`onClick`]))),(B(),j(et,{onResize:this.handleNavResize},{default:()=>(B(),x(`div`,{class:R(`${e}-tabs-nav-scroll-wrapper`),ref:`scrollWrapperElRef`},[[`top`,`bottom`].includes(M)?(B(),j(dt,{key:0,ref:`xScrollInstRef`,onScroll:this.handleScroll},{default:A},1032,[`onScroll`])):(B(),x(`div`,{key:1,class:R(`${e}-tabs-nav-y-scroll`),onScroll:this.handleScroll,ref:`yScrollElRef`},[G(()=>A())],42,[`onScroll`]))],2))},1032,[`onResize`])),G(()=>h&&m&&(B(),j(cn,{mergedClsPrefix:e,type:`next`,vertical:M===`left`||M===`right`,disabled:L,rtl:!!y,theme:v.peers.Button,themeOverrides:v.peerOverrides.Button,onClick:g},null,8,[`mergedClsPrefix`,`vertical`,`disabled`,`rtl`,`theme`,`themeOverrides`,`onClick`])))],64)),r&&i&&D?(B(),x(f,{key:2},[G(()=>tr(i,!0))],64)):G(()=>null),G(()=>o(C,t=>t&&(B(),x(`div`,{class:R(`${e}-tabs-nav__suffix`)},[G(()=>t)],2))))],2),G(()=>E&&(this.animated&&(M===`top`||M===`bottom`)?(B(),x(`div`,{key:1,ref:`tabsPaneWrapperRef`,style:_(u),class:R([`${e}-tabs-pane-wrapper`,l])},[G(()=>er(w,this.mergedValue,this.renderedNames,this.onAnimationBeforeLeave,this.onAnimationEnter,this.onAnimationAfterEnter,this.animationDirection))],6)):er(w,this.mergedValue,this.renderedNames)))],6)}});function er(e,t,n,r,i,a,o){let s=[];return e.forEach(e=>{let{name:r,displayDirective:i,"display-directive":a}=e.props,o=e=>i===e||a===e,c=t===r;if(e.key!==void 0&&(e.key=r),c||o(`show`)||o(`show:lazy`)&&n.has(r)){n.has(r)||n.add(r);let t=!o(`if`);s.push(t?y(e,[[O,c]]):e)}}),o?(B(),j(A,{name:`${o}-transition`,onBeforeLeave:r,onEnter:i,onAfterEnter:a},{default:()=>s},1032,[`name`,`onBeforeLeave`,`onEnter`,`onAfterEnter`])):s}function tr(e,t){return B(),j(on,{ref:`addTabInstRef`,key:`__addable`,name:`__addable`,internalCreatedByPane:!0,internalAddable:!0,internalLeftPadded:t,disabled:typeof e==`object`&&e.disabled},null,8,[`internalLeftPadded`,`disabled`])}function nr(e){let t=se(e);return t.props?t.props.internalLeftPadded=!0:t.props={internalLeftPadded:!0},t}function rr(e){return Array.isArray(e.dynamicProps)?e.dynamicProps.includes(`internalLeftPadded`)||e.dynamicProps.push(`internalLeftPadded`):e.dynamicProps=[`internalLeftPadded`],e}var ir={class:`na-page`},ar={key:0,role:`alert`,class:`na-field-error`},or={key:1,class:`na-muted`},sr={class:`na-queues`},cr=[`aria-pressed`,`onClick`],lr={class:`na-queue-name`},ur={class:`na-muted`},dr={class:`na-counts`},ei={class:`na-muted`},ti={key:2,class:`na-crud`},ni={class:`na-throughput`},ri={key:0},ii={key:1,class:`na-muted`},ai=[`aria-label`],oi=[`x`,`y`,`width`,`height`],si=[`x`,`y`,`width`,`height`],ci={key:0,class:`na-bulk`,style:{margin:`8px 0`}},li=5e3,ui=lt(X({__name:`QueuesView`,props:{tool:{}},setup(e){let t=[`pending`,`delayed`,`running`,`failed`];re.value=e.tool.label;let n=ot(),r=st(),a=h([]),o=h(!1),s=h(null),c=h(null),l=h(null),u=h(`pending`),L=h([]),g=h([]),_=h(!1),v=null,y=!0,b=e.tool.endpoint.replace(/\/$/,``),w=d(()=>a.value.find(e=>e.name===l.value)??null);function T(e){if(e===null||e===``)return``;let t=new Date(typeof e==`number`&&e<1e12?e*1e3:e);return Number.isNaN(t.getTime())?String(e):t.toLocaleString(void 0,{dateStyle:`short`,timeStyle:`medium`})}async function E(){if(l.value===null){L.value=[];return}let e=`${b}/${encodeURIComponent(l.value)}/jobs?state=${u.value}&limit=50`,t=await U(`GET`,e);L.value=t.data;let n=new Set(t.data.map(e=>e.id));g.value=g.value.filter(e=>n.has(e))}async function O(){try{let e=await U(`GET`,b);a.value=e.queues,o.value=e.canManage,s.value=e.generatedAt,l.value!==null&&e.queues.some(e=>e.name===l.value)||(l.value=e.queues[0]?.name??null),await E(),c.value=null}catch(e){c.value=e instanceof Error?e.message:String(e)}}function A(){v!==null&&(clearTimeout(v),v=null)}async function j(){A(),y&&document.visibilityState===`visible`&&(await O(),y&&document.visibilityState===`visible`&&(v=setTimeout(j,li)))}function M(){document.visibilityState===`visible`?j():A()}ae(()=>{document.addEventListener(`visibilitychange`,M),j()}),te(()=>{y=!1,A(),document.removeEventListener(`visibilitychange`,M)}),D([l,u],()=>{g.value=[],E().catch(e=>{c.value=e instanceof Error?e.message:String(e)})});async function P(e,t,r,i){if(w.value!==null){_.value=!0;try{let a=await U(e,`${b}/${encodeURIComponent(w.value.name)}${t}`,r);n.success(K(i===`retried`?`queue_retried`:`queue_forgotten`,{count:a[i]??0})),g.value=[],await O()}catch(e){n.error(e instanceof Z?e.message:String(e))}finally{_.value=!1}}}function I(e,t){let n=t?{all:!0}:{ids:g.value},i=()=>P(`POST`,`/failed/${e}`,n,e===`retry`?`retried`:`forgotten`);e===`retry`&&!t?i():r.warning({title:K(e===`retry`?`queue_retry_all`:t?`queue_forget_all`:`queue_forget`),content:K(t?`queue_confirm_all`:`queue_confirm_selected`,{count:g.value.length}),positiveText:K(`confirm`),negativeText:K(`cancel`),onPositiveClick:i})}let p=d(()=>{let e=[],t=u.value===`failed`;return t&&o.value&&e.push({type:`selection`}),e.push({title:K(`queue_job_id`),key:`id`,width:120,ellipsis:{tooltip:!0},render:e=>Y(`span`,{class:`na-mono`},e.id)},{title:K(`queue_job_name`),key:`name`,minWidth:160,ellipsis:{tooltip:!0},render:e=>e.name??``},{title:K(`queue_attempts`),key:`attempts`,width:100,render:e=>e.maxAttempts===null?String(e.attempts):`${e.attempts} / ${e.maxAttempts}`}),t?(e.push({title:K(`queue_failed_at`),key:`failedAt`,width:190,render:e=>T(e.failedAt)},{title:K(`queue_failure`),key:`failure`,minWidth:220,ellipsis:{tooltip:!0},render:e=>Y(`span`,{class:`na-mono`},e.failure??``)}),o.value&&e.push({title:K(`actions`),key:`actions`,width:170,render:e=>Y(`div`,{class:`na-bulk`},[Y(S,{size:`tiny`,disabled:_.value,onClick:()=>(e=>P(`POST`,`/failed/${encodeURIComponent(e)}/retry`,void 0,`retried`))(e.id)},{default:()=>K(`queue_retry`)}),Y(S,{size:`tiny`,type:`error`,ghost:!0,disabled:_.value,onClick:()=>(e=>P(`DELETE`,`/failed/${encodeURIComponent(e)}`,void 0,`forgotten`))(e.id)},{default:()=>K(`queue_forget`)})])})):e.push({title:u.value===`running`?K(`queue_lease_until`):K(`queue_available_at`),key:`when`,width:200,render:e=>T(u.value===`running`?e.leaseUntil:e.availableAt)}),e}),ee=d(()=>{let e=w.value?.throughput.series??[],t=Math.max(1,...e.map(e=>e.processed+e.failed)),n=600/Math.max(e.length,60);return e.map((e,r)=>{let i=e.processed/t*46,a=e.failed/t*46;return{x:r*n+1,width:Math.max(n-2,1),ok:i,ko:a,label:`${T(e.t)}: ${e.processed} / ${e.failed}`}})});return(e,n)=>(B(),x(`section`,ir,[c.value===null?F(``,!0):(B(),x(`p`,ar,k(c.value),1)),a.value.length===0&&c.value===null?(B(),x(`p`,or,k(m(K)(`queue_none`)),1)):F(``,!0),N(`div`,sr,[(B(!0),x(f,null,tt(a.value,e=>(B(),x(`button`,{key:e.name,type:`button`,class:C([`na-queue`,{active:e.name===l.value}]),"aria-pressed":e.name===l.value,onClick:t=>l.value=e.name},[N(`span`,lr,[z(k(e.name)+` `,1),N(`span`,ur,k(e.driver),1)]),N(`span`,dr,[(B(),x(f,null,tt(t,t=>N(`span`,{key:t,class:`na-count`},[N(`strong`,{class:C({"na-field-error":t===`failed`&&e.counts.failed>0})},k(e.counts[t]),3),N(`span`,ei,k(m(K)(`queue_${t}`)),1)])),64))])],10,cr))),128))]),w.value===null?F(``,!0):(B(),x(`div`,ti,[N(`div`,ni,[N(`span`,null,k(m(K)(`queue_processed_hour`,{count:w.value.throughput.processed})),1),N(`span`,null,k(m(K)(`queue_failed_hour`,{count:w.value.throughput.failed})),1),N(`span`,null,k(m(K)(`queue_per_minute`,{count:w.value.throughput.perMinute.toFixed(1)})),1),w.value.throughput.avgMs===null?F(``,!0):(B(),x(`span`,ri,k(m(K)(`queue_avg_ms`,{ms:Math.round(w.value.throughput.avgMs)})),1)),s.value===null?F(``,!0):(B(),x(`span`,ii,k(m(K)(`queue_updated`,{time:T(s.value)})),1))]),(B(),x(`svg`,{class:`na-bars`,viewBox:`0 0 600 48`,preserveAspectRatio:`none`,role:`img`,"aria-label":m(K)(`queue_series`)},[(B(!0),x(f,null,tt(ee.value,(e,t)=>(B(),x(`g`,{key:t},[N(`title`,null,k(e.label),1),N(`rect`,{class:`ok`,x:e.x,y:48-e.ok-e.ko,width:e.width,height:e.ok},null,8,oi),N(`rect`,{class:`ko`,x:e.x,y:48-e.ko,width:e.width,height:e.ko},null,8,si)]))),128))],8,ai)),Q(m(dn),{value:u.value,"onUpdate:value":n[0]||=e=>u.value=e,type:`line`},{default:i(()=>[(B(),x(f,null,tt(t,e=>Q(m(on),{key:e,name:e},{default:i(()=>[z(k((e=>`${K(`queue_${e}`)} (${w.value?.counts[e]??0})`)(e)),1)]),_:2},1032,[`name`])),64))]),_:1},8,[`value`]),u.value===`failed`&&o.value?(B(),x(`div`,ci,[Q(m(S),{size:`small`,disabled:_.value||g.value.length===0,onClick:n[1]||=e=>I(`retry`,!1)},{default:i(()=>[z(k(m(K)(`queue_retry_selected`)),1)]),_:1},8,[`disabled`]),Q(m(S),{size:`small`,disabled:_.value||g.value.length===0,onClick:n[2]||=e=>I(`forget`,!1)},{default:i(()=>[z(k(m(K)(`queue_forget_selected`)),1)]),_:1},8,[`disabled`]),Q(m(S),{size:`small`,disabled:_.value||w.value.counts.failed===0,onClick:n[3]||=e=>I(`retry`,!0)},{default:i(()=>[z(k(m(K)(`queue_retry_all`)),1)]),_:1},8,[`disabled`]),Q(m(S),{size:`small`,type:`error`,ghost:``,disabled:_.value||w.value.counts.failed===0,onClick:n[4]||=e=>I(`forget`,!0)},{default:i(()=>[z(k(m(K)(`queue_forget_all`)),1)]),_:1},8,[`disabled`])])):F(``,!0),Q(m(at),{"checked-row-keys":g.value,"onUpdate:checkedRowKeys":n[5]||=e=>g.value=e,columns:p.value,data:L.value,"row-key":e=>e.id,size:`small`,bordered:!1},null,8,[`checked-row-keys`,`columns`,`data`,`row-key`])]))]))}}),[[`__scopeId`,`data-v-a696dff8`]]);export{ui as default};