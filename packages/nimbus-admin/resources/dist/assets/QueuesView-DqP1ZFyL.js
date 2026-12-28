import{$r as h,A as e,Ar as t,At as _,Di as i,Ei as a,Et as o,Fr as s,Ft as c,Hi as l,Hr as u,It as d,Jr as f,L,Li as m,Mr as n,Ni as g,Nr as r,Nt as v,Oi as y,Pr as b,Qr as x,R as S,Ri as C,Sn as w,Sr as T,St as E,Vi as D,Wr as O,Xr as k,Xt as A,Yr as j,Yt as M,Zr as N,_i as P,an as F,ci as I,d as ee,di as p,dn as R,gn as te,hi as ne,ht as re,i as ie,ii as z,jr as B,ki as ae,kt as oe,l as V,mn as H,mt as U,ni as W,o as G,pi as se,pn as K,q,qr as J,qt as ce,s as le,si as Y,ti as X,tt as ue,ui as Z,un as de,ut as Q,vi as et,wn as tt,yi as $,yn as nt,zi as rt}from"./index-C5nzjsXM.js";import{_ as it,i as at,n as ot,r as st,t as ct}from"./Add-DqYwDm0a.js";import{t as lt}from"./_plugin-vue_export-helper-BDNMzG2s.js";var ut=U(`.v-x-scroll`,{overflow:`auto`,scrollbarWidth:`none`},[U(`&::-webkit-scrollbar`,{width:0,height:0})]),dt=z({name:`XScroll`,props:{disabled:Boolean,onScroll:Function},setup(){let e=g(null),t=te();return ut.mount({id:`vueuc/x-scroll`,head:!0,anchorMetaName:re,ssr:t}),Object.assign({selfRef:e,handleWheel:function(e){e.currentTarget.offsetWidth<e.currentTarget.scrollWidth&&e.deltaY!==0&&(e.currentTarget.scrollLeft+=e.deltaY+e.deltaX,e.preventDefault())}},{scrollTo(...t){var n;(n=e.value)==null||n.scrollTo(...t)}})},render(){return Y(`div`,{ref:`selfRef`,onScroll:this.onScroll,onWheel:this.disabled?void 0:this.handleWheel,class:`v-x-scroll`},this.$slots)}}),en=z({name:`ChevronLeft`,render(){return(()=>{let e=de(`dfe229c2639b2082`);return e[0]||=k(`svg`,{viewBox:`0 0 16 16`,fill:`none`,xmlns:`http://www.w3.org/2000/svg`},[k(`path`,{d:`M10.3536 3.14645C10.5488 3.34171 10.5488 3.65829 10.3536 3.85355L6.20711 8L10.3536 12.1464C10.5488 12.3417 10.5488 12.6583 10.3536 12.8536C10.1583 13.0488 9.84171 13.0488 9.64645 12.8536L5.14645 8.35355C4.95118 8.15829 4.95118 7.84171 5.14645 7.64645L9.64645 3.14645C9.84171 2.95118 10.1583 2.95118 10.3536 3.14645Z`,fill:`currentColor`})],-1)})()}}),tn=w(`n-tabs`),nn={tab:[String,Number,Object,Function],name:{type:[String,Number],required:!0},disabled:Boolean,displayDirective:{type:String,default:`if`},closable:{type:Boolean,default:void 0},tabProps:Object,label:[String,Number,Object,Function]};z({__TAB_PANE__:!0,name:`TabPane`,alias:[`TabPanel`],props:nn,slots:Object,setup(e){let t=I(tn,null);return t||tt(`tab-pane`,"`n-tab-pane` must be placed inside `n-tabs`."),{style:t.paneStyleRef,class:t.paneClassRef,mergedClsPrefix:t.mergedClsPrefixRef}},render(){return P(),h(`div`,{class:R([`${this.mergedClsPrefix}-tab-pane`,this.class]),style:D(this.style)},[H(()=>this.$slots.default?.())],6)}});var rn=[`data-name`,`data-disabled`],an={internalLeftPadded:Boolean,internalAddable:Boolean,internalCreatedByPane:Boolean,...e(nn,[`displayDirective`])},on=z({__TAB__:!0,inheritAttrs:!1,name:`Tab`,props:an,setup(e){let{mergedClsPrefixRef:t,valueRef:n,typeRef:r,closableRef:i,tabStyleRef:a,addTabStyleRef:o,tabClassRef:s,addTabClassRef:c,tabChangeIdRef:l,onBeforeLeaveRef:u,triggerRef:d,handleAdd:f,activateTab:L,handleClose:m}=I(tn);return{trigger:d,mergedClosable:j(()=>{if(e.internalAddable)return!1;let{closable:t}=e;return t===void 0?i.value:t}),style:a,addStyle:o,tabClass:s,addTabClass:c,clsPrefix:t,value:n,type:r,handleClose(t){t.stopPropagation(),e.disabled||m(e.name)},activateTab(){if(e.disabled)return;if(e.internalAddable){f();return}let{name:t}=e,r=++l.id;if(t!==n.value){let{value:i}=u;i?Promise.resolve(i(e.name,n.value)).then(e=>{e&&l.id===r&&L(t)}):L(t)}}}},render(){let{internalAddable:e,clsPrefix:t,name:n,disabled:r,label:i,tab:a,value:o,mergedClosable:s,trigger:c,$slots:{default:l}}=this,u=i??a;return P(),h(`div`,{class:R(`${t}-tabs-tab-wrapper`)},[this.internalLeftPadded?(P(),h(`div`,{key:0,class:R(`${t}-tabs-tab-pad`)},null,2)):H(()=>null),(P(),h(`div`,Z({key:n,"data-name":n,"data-disabled":r?!0:void 0},Z({class:[`${t}-tabs-tab`,o===n&&`${t}-tabs-tab--active`,r&&`${t}-tabs-tab--disabled`,s&&`${t}-tabs-tab--closable`,e&&`${t}-tabs-tab--addable`,e?this.addTabClass:this.tabClass],onClick:c===`click`?this.activateTab:void 0,onMouseenter:c===`hover`?this.activateTab:void 0,style:e?this.addStyle:this.style},this.internalCreatedByPane?this.tabProps||{}:this.$attrs)),[k(`span`,{class:R(`${t}-tabs-tab__label`)},[e?(P(),h(J,{key:0},[k(`div`,{class:R(`${t}-tabs-tab__height-placeholder`)},`\xA0`,2),(P(),N(ce,{clsPrefix:t},{default:()=>(P(),N(ct))},1032,[`clsPrefix`]))],64)):(P(),h(J,{key:1},[l?(P(),h(J,{key:0},[H(()=>l())],64)):(P(),h(J,{key:1},[typeof u==`object`?(P(),h(J,{key:0},[H(()=>u)],64)):(P(),h(J,{key:1},[H(()=>q(u??n))],64))],64))],64))],2),s&&this.type===`card`?(P(),N(ue,{key:0,clsPrefix:t,class:R(`${t}-tabs-tab__close`),onClick:this.handleClose,disabled:r},null,8,[`clsPrefix`,`class`,`onClick`,`disabled`])):H(()=>null)],16,rn))],2)}}),sn=B(`tabs`,`
 box-sizing: border-box;
 width: 100%;
 display: flex;
 flex-direction: column;
 transition:
 background-color .3s var(--n-bezier),
 border-color .3s var(--n-bezier);
`,[t(`&.transition-disabled`,[B(`tabs-tab`,`
 transition: none !important;
 `),B(`tabs-nav-scroll-content`,`
 transition: none !important;
 `),B(`tabs-tab-pad`,`
 transition: none !important;
 `)]),r(`segment-type`,[B(`tabs-rail`,[t(`&.transition-disabled`,[B(`tabs-capsule`,`
 transition: none;
 `)])])]),r(`top`,[B(`tab-pane`,`
 padding: var(--n-pane-padding-top) var(--n-pane-padding-right) var(--n-pane-padding-bottom) var(--n-pane-padding-left);
 `)]),r(`left`,[B(`tab-pane`,`
 padding: var(--n-pane-padding-right) var(--n-pane-padding-bottom) var(--n-pane-padding-left) var(--n-pane-padding-top);
 `)]),r(`left, right`,`
 flex-direction: row;
 `,[B(`tabs-bar`,`
 width: 2px;
 right: 0;
 transition:
 top .2s var(--n-bezier),
 max-height .2s var(--n-bezier),
 background-color .3s var(--n-bezier);
 `),B(`tabs-tab`,`
 padding: var(--n-tab-padding-vertical); 
 `)]),r(`right`,`
 flex-direction: row-reverse;
 `,[B(`tab-pane`,`
 padding: var(--n-pane-padding-left) var(--n-pane-padding-top) var(--n-pane-padding-right) var(--n-pane-padding-bottom);
 `),B(`tabs-bar`,`
 left: 0;
 `)]),r(`bottom`,`
 flex-direction: column-reverse;
 justify-content: flex-end;
 `,[B(`tab-pane`,`
 padding: var(--n-pane-padding-bottom) var(--n-pane-padding-right) var(--n-pane-padding-top) var(--n-pane-padding-left);
 `),B(`tabs-bar`,`
 top: 0;
 `)]),B(`tabs-rail`,`
 position: relative;
 padding: 3px;
 border-radius: var(--n-tab-border-radius);
 width: 100%;
 background-color: var(--n-color-segment);
 transition: background-color .3s var(--n-bezier);
 display: flex;
 align-items: center;
 `,[B(`tabs-capsule`,`
 border-radius: var(--n-tab-border-radius);
 position: absolute;
 left: 0;
 top: 0;
 pointer-events: none;
 background-color: var(--n-tab-color-segment);
 box-shadow: 0 1px 3px 0 rgba(0, 0, 0, .08);
 transition: transform 0.3s var(--n-bezier);
 `),B(`tabs-tab-wrapper`,`
 flex-basis: 0;
 flex-grow: 1;
 display: flex;
 align-items: center;
 justify-content: center;
 `,[B(`tabs-tab`,`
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
 `)])])]),r(`flex`,[B(`tabs-nav`,`
 width: 100%;
 position: relative;
 `,[B(`tabs-wrapper`,`
 width: 100%;
 `,[B(`tabs-tab`,`
 margin-right: 0;
 `)])])]),B(`tabs-nav`,`
 box-sizing: border-box;
 line-height: 1.5;
 display: flex;
 transition: border-color .3s var(--n-bezier);
 `,[n(`prefix, suffix`,`
 display: flex;
 align-items: center;
 `),n(`prefix`,`padding-right: 16px;`),n(`suffix`,`padding-left: 16px;`)]),r(`top, bottom`,[t(`>`,[B(`tabs-nav`,[B(`tabs-nav-scroll-wrapper`,[t(`&::before`,`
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
 `)])])])])]),r(`left, right`,[B(`tabs-nav-scroll-content`,`
 flex-direction: column;
 `),t(`>`,[B(`tabs-nav`,[B(`tabs-nav-scroll-wrapper`,[t(`&::before`,`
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
 `)])])])])]),B(`tabs-nav-scroll-wrapper`,`
 flex: 1;
 position: relative;
 overflow: hidden;
 `,[B(`tabs-nav-y-scroll`,`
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
 `)])]),B(`tabs-nav-scroll-content`,`
 display: flex;
 position: relative;
 min-width: 100%;
 min-height: 100%;
 width: fit-content;
 box-sizing: border-box;
 `),B(`tabs-wrapper`,`
 display: inline-flex;
 flex-wrap: nowrap;
 position: relative;
 `),B(`tabs-tab-wrapper`,`
 display: flex;
 flex-wrap: nowrap;
 flex-shrink: 0;
 flex-grow: 0;
 `),B(`tabs-tab`,`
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
 `)]),B(`tabs-bar`,`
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
 `)]),B(`tabs-pane-wrapper`,`
 position: relative;
 overflow: hidden;
 transition: max-height .2s var(--n-bezier);
 `),B(`tab-pane`,`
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
 `)]),B(`tabs-tab-pad`,`
 box-sizing: border-box;
 width: var(--n-tab-gap);
 flex-grow: 0;
 flex-shrink: 0;
 `),r(`line-type, bar-type`,[B(`tabs-tab`,`
 font-weight: var(--n-tab-font-weight);
 box-sizing: border-box;
 vertical-align: bottom;
 `,[t(`&:hover`,{color:`var(--n-tab-text-color-hover)`}),r(`active`,`
 color: var(--n-tab-text-color-active);
 font-weight: var(--n-tab-font-weight-active);
 `),r(`disabled`,{color:`var(--n-tab-text-color-disabled)`})])]),B(`tabs-nav`,[n(`prefix, suffix`,`
 border-color: var(--n-tab-border-color);
 `),B(`tabs-nav-scroll-content`,`
 border-color: var(--n-tab-border-color);
 `),r(`line-type`,[r(`top`,[n(`prefix, suffix`,`
 border-bottom: 1px solid var(--n-tab-border-color);
 `),B(`tabs-nav-scroll-content`,`
 border-bottom: 1px solid var(--n-tab-border-color);
 `),B(`tabs-bar`,`
 bottom: -1px;
 `)]),r(`left`,[n(`prefix, suffix`,`
 border-right: 1px solid var(--n-tab-border-color);
 `),B(`tabs-nav-scroll-content`,`
 border-right: 1px solid var(--n-tab-border-color);
 `),B(`tabs-bar`,`
 right: -1px;
 `)]),r(`right`,[n(`prefix, suffix`,`
 border-left: 1px solid var(--n-tab-border-color);
 `),B(`tabs-nav-scroll-content`,`
 border-left: 1px solid var(--n-tab-border-color);
 `),B(`tabs-bar`,`
 left: -1px;
 `)]),r(`bottom`,[n(`prefix, suffix`,`
 border-top: 1px solid var(--n-tab-border-color);
 `),B(`tabs-nav-scroll-content`,`
 border-top: 1px solid var(--n-tab-border-color);
 `),B(`tabs-bar`,`
 top: -1px;
 `)]),n(`prefix, suffix`,`
 transition: border-color .3s var(--n-bezier);
 `),B(`tabs-nav-scroll-content`,`
 transition: border-color .3s var(--n-bezier);
 `),B(`tabs-bar`,`
 border-radius: 0;
 `)]),r(`card-type`,[n(`prefix, suffix`,`
 transition: border-color .3s var(--n-bezier);
 `),B(`tabs-pad`,`
 flex-grow: 1;
 transition: border-color .3s var(--n-bezier);
 `),B(`tabs-tab-pad`,`
 transition: border-color .3s var(--n-bezier);
 `),B(`tabs-tab`,`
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
 `),B(`tabs-wrapper`,`
 flex-direction: column;
 `),B(`tabs-tab-wrapper`,`
 flex-direction: column;
 `,[B(`tabs-tab-pad`,`
 height: var(--n-tab-gap-vertical);
 width: 100%;
 `)])]),r(`top`,[r(`card-type`,[B(`tabs-scroll-padding`,`border-bottom: 1px solid var(--n-tab-border-color);`),n(`prefix, suffix`,`
 border-bottom: 1px solid var(--n-tab-border-color);
 `),B(`tabs-tab`,`
 border-top-left-radius: var(--n-tab-border-radius);
 border-top-right-radius: var(--n-tab-border-radius);
 `,[r(`active`,`
 border-bottom: 1px solid #0000;
 `)]),B(`tabs-tab-pad`,`
 border-bottom: 1px solid var(--n-tab-border-color);
 `),B(`tabs-pad`,`
 border-bottom: 1px solid var(--n-tab-border-color);
 `)])]),r(`left`,[r(`card-type`,[B(`tabs-scroll-padding`,`border-right: 1px solid var(--n-tab-border-color);`),n(`prefix, suffix`,`
 border-right: 1px solid var(--n-tab-border-color);
 `),B(`tabs-tab`,`
 border-top-left-radius: var(--n-tab-border-radius);
 border-bottom-left-radius: var(--n-tab-border-radius);
 `,[r(`active`,`
 border-right: 1px solid #0000;
 `)]),B(`tabs-tab-pad`,`
 border-right: 1px solid var(--n-tab-border-color);
 `),B(`tabs-pad`,`
 border-right: 1px solid var(--n-tab-border-color);
 `)])]),r(`right`,[r(`card-type`,[B(`tabs-scroll-padding`,`border-left: 1px solid var(--n-tab-border-color);`),n(`prefix, suffix`,`
 border-left: 1px solid var(--n-tab-border-color);
 `),B(`tabs-tab`,`
 border-top-right-radius: var(--n-tab-border-radius);
 border-bottom-right-radius: var(--n-tab-border-radius);
 `,[r(`active`,`
 border-left: 1px solid #0000;
 `)]),B(`tabs-tab-pad`,`
 border-left: 1px solid var(--n-tab-border-color);
 `),B(`tabs-pad`,`
 border-left: 1px solid var(--n-tab-border-color);
 `)])]),r(`bottom`,[r(`card-type`,[B(`tabs-scroll-padding`,`border-top: 1px solid var(--n-tab-border-color);`),n(`prefix, suffix`,`
 border-top: 1px solid var(--n-tab-border-color);
 `),B(`tabs-tab`,`
 border-bottom-left-radius: var(--n-tab-border-radius);
 border-bottom-right-radius: var(--n-tab-border-radius);
 `,[r(`active`,`
 border-top: 1px solid #0000;
 `)]),B(`tabs-tab-pad`,`
 border-top: 1px solid var(--n-tab-border-color);
 `),B(`tabs-pad`,`
 border-top: 1px solid var(--n-tab-border-color);
 `)])])]),B(`tabs-scroll-button`,[r(`start`,`
 padding-left: 10px;
 padding-right: 6px;
 `),r(`end`,`
 padding-right: 10px;
 padding-left: 6px;
 `),r(`up`,`
 padding-bottom: 10px;
 `),r(`down`,`
 padding-top: 10px;
 `)])]),cn=z({name:`TabsButton`,props:{type:{type:String,default:`next`},mergedClsPrefix:{type:String,required:!0},vertical:Boolean,disabled:Boolean,rtl:Boolean,theme:Object,themeOverrides:Object,onClick:Function},setup(e){return{handleClick:()=>{e.disabled||e.onClick?.(e.type)}}},render(){let{mergedClsPrefix:e,disabled:t,type:n,vertical:r,rtl:i,theme:a,themeOverrides:o,handleClick:s}=this,c=n===`next`,l=r?c:i?!c:c;return P(),N(S,{text:!0,disabled:t,size:`small`,theme:a,themeOverrides:o,onClick:s,class:R([`${e}-tabs-scroll-button`,!r&&n===`prev`&&`${e}-tabs-scroll-button--start`,!r&&n===`next`&&`${e}-tabs-scroll-button--end`,r&&n===`prev`&&`${e}-tabs-scroll-button--up`,r&&n===`next`&&`${e}-tabs-scroll-button--down`])},{icon:()=>(P(),N(ce,{clsPrefix:e,style:D(r?{transform:`rotate(90deg)`}:void 0)},{default:()=>l?(P(),N(L,{key:1})):(P(),N(en,{key:2}))},1032,[`clsPrefix`,`style`]))},1032,[`disabled`,`theme`,`themeOverrides`,`onClick`,`class`])}}),ln=function(e,t,n){var r=!0,i=!0;if(typeof e!=`function`)throw TypeError(`Expected a function`);return T(n)&&(r=`leading`in n?!!n.leading:r,i=`trailing`in n?!!n.trailing:i),it(e,t,{leading:r,maxWait:t,trailing:i})},un={...M.props,value:[String,Number],defaultValue:[String,Number],trigger:{type:String,default:`click`},type:{type:String,default:`bar`},closable:Boolean,justifyContent:String,size:String,placement:{type:String,default:`top`},tabStyle:[String,Object],tabClass:String,addTabStyle:[String,Object],addTabClass:String,barWidth:Number,paneClass:String,paneStyle:[String,Object],paneWrapperClass:String,paneWrapperStyle:[String,Object],addable:[Boolean,Object],tabsPadding:{type:Number,default:0},animated:Boolean,onBeforeLeave:Function,onAdd:Function,"onUpdate:value":[Function,Array],onUpdateValue:[Function,Array],onClose:[Function,Array],labelSize:String,activeName:[String,Number],onActiveNameChange:[Function,Array],showScrollButton:Boolean,centerActiveTab:Boolean},dn=z({name:`Tabs`,props:un,slots:Object,setup(e,{slots:t}){let{mergedClsPrefixRef:n,inlineThemeDisabled:r,mergedComponentPropsRef:o,mergedRtlRef:l}=nt(e),u=E(`Tabs`,l,n),f=j(()=>{let{placement:t}=e;return t===`start`?u?.value?`right`:`left`:t===`end`?u?.value?`left`:`right`:t}),L=M(`Tabs`,`-tabs`,sn,ee,e,n),h=g(null),y=g(null),b=g(null),x=g(null),S=g(null),C=g(null),w=g(null),T=g(!0),D=g(!0),O=v(e,[`labelSize`,`size`]),k=j(()=>O.value?O.value:o?.value?.Tabs?.size||`medium`),N=v(e,[`activeName`,`value`]),P=g(N.value??e.defaultValue??(t.default?oe(t.default())[0]?.props?.name:null)),I=c(N,P),R={id:0},te=j(()=>{if(e.justifyContent&&e.type!==`card`)return{display:`flex`,justifyContent:e.justifyContent}});a(I,()=>{R.id=0,z(),p(()=>{ae()})});function re(){let{value:e}=I;return e===null?null:h.value?.querySelector(`[data-name="${e}"]`)}function ie(e){let{value:t}=b;if(t)for(let n of e)t.style[n]=``}function z(){if(e.type===`card`)return;let t=re();t?function(t){if(e.type===`card`)return;let{value:r}=b;if(!r)return;let i=r.style.opacity===`0`;if(t){let a=`${n.value}-tabs-bar--disabled`,{barWidth:o}=e,s=f.value;if(t.dataset.disabled===`true`?r.classList.add(a):r.classList.remove(a),[`top`,`bottom`].includes(s)){if(ie([`top`,`maxHeight`,`height`]),typeof o==`number`&&t.offsetWidth>=o){let e=Math.floor((t.offsetWidth-o)/2)+t.offsetLeft;r.style.left=`${e}px`,r.style.maxWidth=`${o}px`}else r.style.left=`${t.offsetLeft}px`,r.style.maxWidth=`${t.offsetWidth}px`;r.style.width=`8192px`,i&&(r.style.transition=`none`),r.offsetWidth,i&&(r.style.transition=``,r.style.opacity=`1`)}else{if(ie([`left`,`maxWidth`,`width`]),typeof o==`number`&&t.offsetHeight>=o){let e=Math.floor((t.offsetHeight-o)/2)+t.offsetTop;r.style.top=`${e}px`,r.style.maxHeight=`${o}px`}else r.style.top=`${t.offsetTop}px`,r.style.maxHeight=`${t.offsetHeight}px`;r.style.height=`8192px`,i&&(r.style.transition=`none`),r.offsetHeight,i&&(r.style.transition=``,r.style.opacity=`1`)}}}(t):function(){if(e.type===`card`)return;let{value:t}=b;t&&(t.style.opacity=`0`)}()}function B(e,t,n,r){let i=e.getBoundingClientRect(),a=t.getBoundingClientRect(),o=n?`left`:`top`,s=n?`right`:`bottom`,c=0;r?c=(a[o]+a[s])/2-(i[o]+i[s])/2:a[o]<i[o]?c=a[o]-i[o]:a[s]>i[s]&&(c=a[s]-i[s]),c!==0&&e.scrollBy({[o]:c,behavior:`smooth`})}function ae(){let t=[`top`,`bottom`].includes(f.value),n=re();if(n){if(t){let r=C.value?.$el;if(!r)return;B(r,n,t,e.centerActiveTab)}else{let{value:r}=w;if(!r)return;B(r,n,t,e.centerActiveTab)}}}let V=g(null),H=0,U=null,W={value:[]},G=g(`next`),se=!0;function K(){let{value:e}=b;if(!e)return;se&&=!1;let t=`transition-disabled`;e.classList.add(t),z(),e.classList.remove(t)}let q=g(null);function J({transitionDisabled:e}){let t=h.value;if(!t)return;e&&t.classList.add(`transition-disabled`);let n=re();n&&q.value&&(q.value.style.width=`${n.offsetWidth}px`,q.value.style.height=`${n.offsetHeight}px`,q.value.style.transform=`translate(${n.offsetLeft}px, ${n.offsetTop}px)`,e&&q.value.offsetWidth),e&&t.classList.remove(`transition-disabled`)}a([I],()=>{e.type===`segment`&&p(()=>{J({transitionDisabled:!1})})}),ne(()=>{e.type===`segment`&&J({transitionDisabled:!0})});let ce=0,le=ln(function(t){if(t.contentRect.width===0&&t.contentRect.height===0||ce===t.contentRect.width)return;ce=t.contentRect.width;let{type:n}=e;(n===`line`||n===`bar`)&&(se||e.justifyContent?.startsWith(`space`))&&K(),n!==`segment`&&Q(de())},64);function Y(){let{type:t}=e;t===`line`||t===`bar`?K():t===`segment`&&J({transitionDisabled:!0})}a([()=>e.justifyContent,()=>e.size],()=>{p(()=>{(e.type===`line`||e.type===`bar`)&&K()})}),a([f,()=>u?.value],()=>{p(()=>{Y(),Q(de(),{instantly:!0})})}),a(()=>e.type,()=>{p(()=>{let e=y.value;e&&(e.classList.add(`transition-disabled`),Y(),e.offsetWidth,e.classList.remove(`transition-disabled`))})});let X=g(!1),ue=ln(function(e){let{target:t,contentRect:{width:n,height:r}}=e,i=t.parentElement.parentElement.offsetWidth,a=t.parentElement.parentElement.offsetHeight,o=f.value;if(!X.value)o===`top`||o===`bottom`?i<n&&(X.value=!0):a<r&&(X.value=!0);else{let{value:e}=S;if(!e)return;o===`top`||o===`bottom`?i-n>e.$el.offsetWidth&&(X.value=!1):a-r>e.$el.offsetHeight&&(X.value=!1)}Q(C.value?.$el||null)},64),Z=g(!1);function de(){let e=f.value;return(e===`top`||e===`bottom`?C.value?.$el:w.value)||null}function Q(e,t={instantly:!1}){if(!e)return;let n=t.instantly?x.value:null;n&&n.classList.add(`transition-disabled`);let r=f.value;if(r===`top`||r===`bottom`){let{scrollLeft:t,scrollWidth:n,offsetWidth:r}=e,i=Math.abs(t);T.value=i<=1,D.value=i+r>=n-1,Z.value=r<n-1}else{let{scrollTop:t,scrollHeight:n,offsetHeight:r}=e;T.value=t<=1,D.value=t+r>=n-1,Z.value=r<n-1}n&&(n.offsetWidth,n.classList.remove(`transition-disabled`))}let tt=ln(e=>{Q(e.target)},64);et(tn,{triggerRef:m(e,`trigger`),tabStyleRef:m(e,`tabStyle`),tabClassRef:m(e,`tabClass`),addTabStyleRef:m(e,`addTabStyle`),addTabClassRef:m(e,`addTabClass`),paneClassRef:m(e,`paneClass`),paneStyleRef:m(e,`paneStyle`),mergedClsPrefixRef:n,typeRef:m(e,`type`),closableRef:m(e,`closable`),valueRef:I,tabChangeIdRef:R,onBeforeLeaveRef:m(e,`onBeforeLeave`),activateTab:function(t){let n=I.value,r=`next`;for(let e of W.value){if(e===n)break;if(e===t){r=`prev`;break}}G.value=r,function(t){let{onActiveNameChange:n,onUpdateValue:r,"onUpdate:value":i}=e;n&&_(n,t),r&&_(r,t),i&&_(i,t),P.value=t}(t)},handleClose:function(t){let{onClose:n}=e;n&&_(n,t)},handleAdd:function(){let{onAdd:t}=e;t&&t()}}),d(()=>{z(),ae()}),i(()=>{let{value:e}=x;if(!e)return;let{value:t}=n,r=`${t}-tabs-nav-scroll-wrapper--shadow-start`,i=`${t}-tabs-nav-scroll-wrapper--shadow-end`;T.value?e.classList.remove(r):e.classList.add(r),D.value?e.classList.remove(i):e.classList.add(i)});let $={syncBarPosition:()=>{z()},scrollToCurrentTab:()=>{ae()}},rt=()=>{J({transitionDisabled:!0})},it=j(()=>{let{value:t}=k,{type:n}=e,r=`${t}${{card:`Card`,bar:`Bar`,line:`Line`,segment:`Segment`}[n]}`,{self:{barColor:i,closeIconColor:a,closeIconColorHover:o,closeIconColorPressed:c,tabColor:l,tabBorderColor:u,paneTextColor:d,tabFontWeight:f,tabBorderRadius:m,tabFontWeightActive:h,colorSegment:g,fontWeightStrong:_,tabColorSegment:v,closeSize:y,closeIconSize:b,closeColorHover:x,closeColorPressed:S,closeBorderRadius:C,[s(`panePadding`,t)]:w,[s(`tabPadding`,r)]:T,[s(`tabPaddingVertical`,r)]:E,[s(`tabGap`,r)]:D,[s(`tabGap`,`${r}Vertical`)]:O,[s(`tabTextColor`,n)]:A,[s(`tabTextColorActive`,n)]:j,[s(`tabTextColorHover`,n)]:M,[s(`tabTextColorDisabled`,n)]:N,[s(`tabFontSize`,t)]:P},common:{cubicBezierEaseInOut:I}}=L.value;return{"--n-bezier":I,"--n-color-segment":g,"--n-bar-color":i,"--n-tab-font-size":P,"--n-tab-text-color":A,"--n-tab-text-color-active":j,"--n-tab-text-color-disabled":N,"--n-tab-text-color-hover":M,"--n-pane-text-color":d,"--n-tab-border-color":u,"--n-tab-border-radius":m,"--n-close-size":y,"--n-close-icon-size":b,"--n-close-color-hover":x,"--n-close-color-pressed":S,"--n-close-border-radius":C,"--n-close-icon-color":a,"--n-close-icon-color-hover":o,"--n-close-icon-color-pressed":c,"--n-tab-color":l,"--n-tab-font-weight":f,"--n-tab-font-weight-active":h,"--n-tab-padding":T,"--n-tab-padding-vertical":E,"--n-tab-gap":D,"--n-tab-gap-vertical":O,"--n-pane-padding-left":F(w,`left`),"--n-pane-padding-right":F(w,`right`),"--n-pane-padding-top":F(w,`top`),"--n-pane-padding-bottom":F(w,`bottom`),"--n-font-weight-strong":_,"--n-tab-color-segment":v}}),at=r?A(`tabs`,j(()=>`${k.value[0]}${e.type[0]}`),it,e):void 0;return{mergedClsPrefix:n,mergedValue:I,renderedNames:new Set,segmentCapsuleElRef:q,tabsPaneWrapperRef:V,tabsElRef:h,selfElRef:y,barElRef:b,addTabInstRef:S,xScrollInstRef:C,scrollWrapperElRef:x,addTabFixed:X,tabWrapperStyle:te,handleNavResize:le,mergedSize:k,handleScroll:tt,handleTabsResize:ue,cssVars:r?void 0:it,themeClass:at?.themeClass,animationDirection:G,renderNameListRef:W,yScrollElRef:w,handleSegmentResize:rt,onAnimationBeforeLeave:function(e){let t=V.value;if(t){H=e.getBoundingClientRect().height;let n=`${H}px`,r=()=>{t.style.height=n,t.style.maxHeight=n};U?(r(),U(),U=null):U=r}},onAnimationEnter:function(e){let t=V.value;if(t){let n=e.getBoundingClientRect().height,r=()=>{document.body.offsetHeight,t.style.maxHeight=`${n}px`,t.style.height=`${Math.max(H,n)}px`};U?(U(),U=null,r()):U=r}},onAnimationAfterEnter:function(){let t=V.value;if(t){t.style.maxHeight=``,t.style.height=``;let{paneWrapperStyle:n}=e;if(typeof n==`string`)t.style.cssText=n;else if(n){let{maxHeight:e,height:r}=n;e!==void 0&&(t.style.maxHeight=e),r!==void 0&&(t.style.height=r)}}},onRender:at?.onRender,startReachedRef:T,endReachedRef:D,isOverflow:Z,handleButtonClick:function(e){if([`top`,`bottom`].includes(f.value)){let{value:t}=C;if(!t)return;let n=t.$el;if(!n)return;let r=n.offsetWidth,i=!!u?.value,a=e===`next`?r:-r;n.scrollBy({left:i?-a:a,behavior:`smooth`})}else{let{value:t}=w;if(!t)return;let n=t.offsetHeight,r=e===`next`?t.scrollTop+n:t.scrollTop-n;t.scrollTo({top:r,left:0,behavior:`smooth`})}},mergedTheme:L,rtlEnabled:u,mergedPlacement:f,...$}},render(){let{mergedClsPrefix:e,type:t,mergedPlacement:n,addTabFixed:r,addable:i,mergedSize:a,renderNameListRef:s,onRender:c,paneWrapperClass:l,paneWrapperStyle:u,startReachedRef:d,endReachedRef:f,isOverflow:L,showScrollButton:m,handleButtonClick:g,mergedTheme:_,rtlEnabled:v,$slots:{default:y,prefix:b,suffix:x}}=this;c?.();let S=y?oe(y()).filter(e=>e.type.__TAB_PANE__===!0):[],C=y?oe(y()).filter(e=>e.type.__TAB__===!0):[],w=!C.length,T=t===`card`,E=t===`segment`,O=!T&&!E&&this.justifyContent;s.value=[];let A=()=>{let t=(P(),h(`div`,{style:D(this.tabWrapperStyle),class:R(`${e}-tabs-wrapper`)},[O?H(()=>null):(P(),h(`div`,{key:1,class:R(`${e}-tabs-scroll-padding`),style:D(n===`top`||n===`bottom`?{width:`${this.tabsPadding}px`}:{height:`${this.tabsPadding}px`})},null,6)),w?(P(),h(J,{key:2},[H(()=>S.map((e,t)=>(s.value.push(e.props.name),rr((P(),N(on,Z(e.props,{internalCreatedByPane:!0,internalLeftPadded:t!==0&&(!O||O===`center`||O===`start`||O===`end`)}),K(e.children?{default:e.children.tab}:void 0),1040,[`internalLeftPadded`]))))))],64)):(P(),h(J,{key:3},[H(()=>C.map((e,t)=>(s.value.push(e.props.name),rr(t!==0&&!O?nr(e):e))))],64)),!r&&i&&T?(P(),h(J,{key:4},[H(()=>tr(i,(w?S.length:C.length)!==0))],64)):H(()=>null),O?H(()=>null):(P(),h(`div`,{key:7,class:R(`${e}-tabs-scroll-padding`),style:D({width:`${this.tabsPadding}px`})},null,6)),T?H(()=>null):(P(),h(`div`,{key:9,ref:`barElRef`,class:R(`${e}-tabs-bar`)},null,2))],6));return P(),h(`div`,{ref:`tabsElRef`,class:R(`${e}-tabs-nav-scroll-content`)},[T&&i?(P(),N(Q,{key:0,onResize:this.handleTabsResize},{default:()=>t},1032,[`onResize`])):(P(),h(J,{key:1},[H(()=>t)],64)),T?(P(),h(`div`,{key:2,class:R(`${e}-tabs-pad`)},null,2)):H(()=>null)],2)},j=E?`top`:n;return P(),h(`div`,{ref:`selfElRef`,class:R([`${e}-tabs`,this.themeClass,`${e}-tabs--${t}-type`,`${e}-tabs--${a}-size`,O&&`${e}-tabs--flex`,`${e}-tabs--${j}`,v&&`${e}-tabs--rtl`]),style:D(this.cssVars)},[k(`div`,{class:R([`${e}-tabs-nav--${t}-type`,`${e}-tabs-nav--${j}`,`${e}-tabs-nav`])},[H(()=>o(b,t=>t&&(P(),h(`div`,{class:R(`${e}-tabs-nav__prefix`)},[H(()=>t)],2)))),E?(P(),N(Q,{key:0,onResize:this.handleSegmentResize},{default:()=>(P(),h(`div`,{class:R(`${e}-tabs-rail`),ref:`tabsElRef`},[k(`div`,{class:R(`${e}-tabs-capsule`),ref:`segmentCapsuleElRef`},[k(`div`,{class:R(`${e}-tabs-wrapper`)},[k(`div`,{class:R(`${e}-tabs-tab`)},null,2)],2)],2),w?(P(),h(J,{key:0},[H(()=>S.map((e,t)=>(s.value.push(e.props.name),P(),N(on,Z(e.props,{internalCreatedByPane:!0,internalLeftPadded:t!==0}),K(e.children?{default:e.children.tab}:void 0),1040,[`internalLeftPadded`]))))],64)):(P(),h(J,{key:1},[H(()=>C.map((e,t)=>(s.value.push(e.props.name),t===0?e:nr(e))))],64))],2))},1032,[`onResize`])):(P(),h(J,{key:1},[H(()=>m&&L&&(P(),N(cn,{mergedClsPrefix:e,type:`prev`,vertical:j===`left`||j===`right`,disabled:d,rtl:!!v,theme:_.peers.Button,themeOverrides:_.peerOverrides.Button,onClick:g},null,8,[`mergedClsPrefix`,`vertical`,`disabled`,`rtl`,`theme`,`themeOverrides`,`onClick`]))),(P(),N(Q,{onResize:this.handleNavResize},{default:()=>(P(),h(`div`,{class:R(`${e}-tabs-nav-scroll-wrapper`),ref:`scrollWrapperElRef`},[[`top`,`bottom`].includes(j)?(P(),N(dt,{key:0,ref:`xScrollInstRef`,onScroll:this.handleScroll},{default:A},1032,[`onScroll`])):(P(),h(`div`,{key:1,class:R(`${e}-tabs-nav-y-scroll`),onScroll:this.handleScroll,ref:`yScrollElRef`},[H(()=>A())],42,[`onScroll`]))],2))},1032,[`onResize`])),H(()=>m&&L&&(P(),N(cn,{mergedClsPrefix:e,type:`next`,vertical:j===`left`||j===`right`,disabled:f,rtl:!!v,theme:_.peers.Button,themeOverrides:_.peerOverrides.Button,onClick:g},null,8,[`mergedClsPrefix`,`vertical`,`disabled`,`rtl`,`theme`,`themeOverrides`,`onClick`])))],64)),r&&i&&T?(P(),h(J,{key:2},[H(()=>tr(i,!0))],64)):H(()=>null),H(()=>o(x,t=>t&&(P(),h(`div`,{class:R(`${e}-tabs-nav__suffix`)},[H(()=>t)],2))))],2),H(()=>w&&(this.animated&&(j===`top`||j===`bottom`)?(P(),h(`div`,{key:1,ref:`tabsPaneWrapperRef`,style:D(u),class:R([`${e}-tabs-pane-wrapper`,l])},[H(()=>er(S,this.mergedValue,this.renderedNames,this.onAnimationBeforeLeave,this.onAnimationEnter,this.onAnimationAfterEnter,this.animationDirection))],6)):er(S,this.mergedValue,this.renderedNames)))],6)}});function er(e,t,n,r,i,a,o){let s=[];return e.forEach(e=>{let{name:r,displayDirective:i,"display-directive":a}=e.props,o=e=>i===e||a===e,c=t===r;if(e.key!==void 0&&(e.key=r),c||o(`show`)||o(`show:lazy`)&&n.has(r)){n.has(r)||n.add(r);let t=!o(`if`);s.push(t?ae(e,[[O,c]]):e)}}),o?(P(),N(u,{name:`${o}-transition`,onBeforeLeave:r,onEnter:i,onAfterEnter:a},{default:()=>s},1032,[`name`,`onBeforeLeave`,`onEnter`,`onAfterEnter`])):s}function tr(e,t){return P(),N(on,{ref:`addTabInstRef`,key:`__addable`,name:`__addable`,internalCreatedByPane:!0,internalAddable:!0,internalLeftPadded:t,disabled:typeof e==`object`&&e.disabled},null,8,[`internalLeftPadded`,`disabled`])}function nr(e){let t=f(e);return t.props?t.props.internalLeftPadded=!0:t.props={internalLeftPadded:!0},t}function rr(e){return Array.isArray(e.dynamicProps)?e.dynamicProps.includes(`internalLeftPadded`)||e.dynamicProps.push(`internalLeftPadded`):e.dynamicProps=[`internalLeftPadded`],e}var ir={class:`na-page`},ar={key:0,role:`alert`,class:`na-field-error`},or={key:1,class:`na-muted`},sr={class:`na-queues`},cr=[`aria-pressed`,`onClick`],lr={class:`na-queue-name`},ur={class:`na-muted`},dr={class:`na-counts`},ei={class:`na-muted`},ti={key:2,class:`na-crud`},ni={class:`na-throughput`},ri={key:0},ii={key:1,class:`na-muted`},ai=[`aria-label`],oi=[`x`,`y`,`width`,`height`],si=[`x`,`y`,`width`,`height`],ci={key:0,class:`na-bulk`,style:{margin:`8px 0`}},li=5e3,ui=lt(z({__name:`QueuesView`,props:{tool:{}},setup(e){let t=[`pending`,`delayed`,`running`,`failed`];ie.value=e.tool.label;let n=ot(),r=st(),i=g([]),o=g(!1),s=g(null),c=g(null),u=g(null),d=g(`pending`),f=g([]),L=g([]),m=g(!1),_=null,v=!0,b=e.tool.endpoint.replace(/\/$/,``),w=j(()=>i.value.find(e=>e.name===u.value)??null);function T(e){if(e===null||e===``)return``;let t=new Date(typeof e==`number`&&e<1e12?e*1e3:e);return Number.isNaN(t.getTime())?String(e):t.toLocaleString(void 0,{dateStyle:`short`,timeStyle:`medium`})}async function E(){if(u.value===null){f.value=[];return}let e=`${b}/${encodeURIComponent(u.value)}/jobs?state=${d.value}&limit=50`,t=await V(`GET`,e);f.value=t.data;let n=new Set(t.data.map(e=>e.id));L.value=L.value.filter(e=>n.has(e))}async function D(){try{let e=await V(`GET`,b);i.value=e.queues,o.value=e.canManage,s.value=e.generatedAt,u.value!==null&&e.queues.some(e=>e.name===u.value)||(u.value=e.queues[0]?.name??null),await E(),c.value=null}catch(e){c.value=e instanceof Error?e.message:String(e)}}function O(){_!==null&&(clearTimeout(_),_=null)}async function A(){O(),v&&document.visibilityState===`visible`&&(await D(),v&&document.visibilityState===`visible`&&(_=setTimeout(A,li)))}function M(){document.visibilityState===`visible`?A():O()}ne(()=>{document.addEventListener(`visibilitychange`,M),A()}),se(()=>{v=!1,O(),document.removeEventListener(`visibilitychange`,M)}),a([u,d],()=>{L.value=[],E().catch(e=>{c.value=e instanceof Error?e.message:String(e)})});async function N(e,t,r,i){if(w.value!==null){m.value=!0;try{let a=await V(e,`${b}/${encodeURIComponent(w.value.name)}${t}`,r);n.success(G(i===`retried`?`queue_retried`:`queue_forgotten`,{count:a[i]??0})),L.value=[],await D()}catch(e){n.error(e instanceof le?e.message:String(e))}finally{m.value=!1}}}function F(e,t){let n=t?{all:!0}:{ids:L.value},i=()=>N(`POST`,`/failed/${e}`,n,e===`retry`?`retried`:`forgotten`);e===`retry`&&!t?i():r.warning({title:G(e===`retry`?`queue_retry_all`:t?`queue_forget_all`:`queue_forget`),content:G(t?`queue_confirm_all`:`queue_confirm_selected`,{count:L.value.length}),positiveText:G(`confirm`),negativeText:G(`cancel`),onPositiveClick:i})}let I=j(()=>{let e=[],t=d.value===`failed`;return t&&o.value&&e.push({type:`selection`}),e.push({title:G(`queue_job_id`),key:`id`,width:120,ellipsis:{tooltip:!0},render:e=>Y(`span`,{class:`na-mono`},e.id)},{title:G(`queue_job_name`),key:`name`,minWidth:160,ellipsis:{tooltip:!0},render:e=>e.name??``},{title:G(`queue_attempts`),key:`attempts`,width:100,render:e=>e.maxAttempts===null?String(e.attempts):`${e.attempts} / ${e.maxAttempts}`}),t?(e.push({title:G(`queue_failed_at`),key:`failedAt`,width:190,render:e=>T(e.failedAt)},{title:G(`queue_failure`),key:`failure`,minWidth:220,ellipsis:{tooltip:!0},render:e=>Y(`span`,{class:`na-mono`},e.failure??``)}),o.value&&e.push({title:G(`actions`),key:`actions`,width:170,render:e=>Y(`div`,{class:`na-bulk`},[Y(S,{size:`tiny`,disabled:m.value,onClick:()=>(e=>N(`POST`,`/failed/${encodeURIComponent(e)}/retry`,void 0,`retried`))(e.id)},{default:()=>G(`queue_retry`)}),Y(S,{size:`tiny`,type:`error`,ghost:!0,disabled:m.value,onClick:()=>(e=>N(`DELETE`,`/failed/${encodeURIComponent(e)}`,void 0,`forgotten`))(e.id)},{default:()=>G(`queue_forget`)})])})):e.push({title:d.value===`running`?G(`queue_lease_until`):G(`queue_available_at`),key:`when`,width:200,render:e=>T(d.value===`running`?e.leaseUntil:e.availableAt)}),e}),ee=j(()=>{let e=w.value?.throughput.series??[],t=Math.max(1,...e.map(e=>e.processed+e.failed)),n=600/Math.max(e.length,60);return e.map((e,r)=>{let i=e.processed/t*46,a=e.failed/t*46;return{x:r*n+1,width:Math.max(n-2,1),ok:i,ko:a,label:`${T(e.t)}: ${e.processed} / ${e.failed}`}})});return(e,n)=>(P(),h(`section`,ir,[c.value===null?x(``,!0):(P(),h(`p`,ar,l(c.value),1)),i.value.length===0&&c.value===null?(P(),h(`p`,or,l(C(G)(`queue_none`)),1)):x(``,!0),k(`div`,sr,[(P(!0),h(J,null,$(i.value,e=>(P(),h(`button`,{key:e.name,type:`button`,class:rt([`na-queue`,{active:e.name===u.value}]),"aria-pressed":e.name===u.value,onClick:t=>u.value=e.name},[k(`span`,lr,[X(l(e.name)+` `,1),k(`span`,ur,l(e.driver),1)]),k(`span`,dr,[(P(),h(J,null,$(t,t=>k(`span`,{key:t,class:`na-count`},[k(`strong`,{class:rt({"na-field-error":t===`failed`&&e.counts.failed>0})},l(e.counts[t]),3),k(`span`,ei,l(C(G)(`queue_${t}`)),1)])),64))])],10,cr))),128))]),w.value===null?x(``,!0):(P(),h(`div`,ti,[k(`div`,ni,[k(`span`,null,l(C(G)(`queue_processed_hour`,{count:w.value.throughput.processed})),1),k(`span`,null,l(C(G)(`queue_failed_hour`,{count:w.value.throughput.failed})),1),k(`span`,null,l(C(G)(`queue_per_minute`,{count:w.value.throughput.perMinute.toFixed(1)})),1),w.value.throughput.avgMs===null?x(``,!0):(P(),h(`span`,ri,l(C(G)(`queue_avg_ms`,{ms:Math.round(w.value.throughput.avgMs)})),1)),s.value===null?x(``,!0):(P(),h(`span`,ii,l(C(G)(`queue_updated`,{time:T(s.value)})),1))]),(P(),h(`svg`,{class:`na-bars`,viewBox:`0 0 600 48`,preserveAspectRatio:`none`,role:`img`,"aria-label":C(G)(`queue_series`)},[(P(!0),h(J,null,$(ee.value,(e,t)=>(P(),h(`g`,{key:t},[k(`title`,null,l(e.label),1),k(`rect`,{class:`ok`,x:e.x,y:48-e.ok-e.ko,width:e.width,height:e.ok},null,8,oi),k(`rect`,{class:`ko`,x:e.x,y:48-e.ko,width:e.width,height:e.ko},null,8,si)]))),128))],8,ai)),W(C(dn),{value:d.value,"onUpdate:value":n[0]||=e=>d.value=e,type:`line`},{default:y(()=>[(P(),h(J,null,$(t,e=>W(C(on),{key:e,name:e},{default:y(()=>[X(l((e=>`${G(`queue_${e}`)} (${w.value?.counts[e]??0})`)(e)),1)]),_:2},1032,[`name`])),64))]),_:1},8,[`value`]),d.value===`failed`&&o.value?(P(),h(`div`,ci,[W(C(S),{size:`small`,disabled:m.value||L.value.length===0,onClick:n[1]||=e=>F(`retry`,!1)},{default:y(()=>[X(l(C(G)(`queue_retry_selected`)),1)]),_:1},8,[`disabled`]),W(C(S),{size:`small`,disabled:m.value||L.value.length===0,onClick:n[2]||=e=>F(`forget`,!1)},{default:y(()=>[X(l(C(G)(`queue_forget_selected`)),1)]),_:1},8,[`disabled`]),W(C(S),{size:`small`,disabled:m.value||w.value.counts.failed===0,onClick:n[3]||=e=>F(`retry`,!0)},{default:y(()=>[X(l(C(G)(`queue_retry_all`)),1)]),_:1},8,[`disabled`]),W(C(S),{size:`small`,type:`error`,ghost:``,disabled:m.value||w.value.counts.failed===0,onClick:n[4]||=e=>F(`forget`,!0)},{default:y(()=>[X(l(C(G)(`queue_forget_all`)),1)]),_:1},8,[`disabled`])])):x(``,!0),W(C(at),{"checked-row-keys":L.value,"onUpdate:checkedRowKeys":n[5]||=e=>L.value=e,columns:I.value,data:f.value,"row-key":e=>e.id,size:`small`,bordered:!1},null,8,[`checked-row-keys`,`columns`,`data`,`row-key`])]))]))}}),[[`__scopeId`,`data-v-a696dff8`]]);export{ui as default};