import{A as e,Ar as t,At as n,Bi as r,Di as i,Ei as a,Et as o,Fr as s,Ft as c,Ii as l,It as u,Jr as d,Kr as f,L as p,Li as m,Mi as h,Mr as g,Nr as _,Nt as v,Oi as y,Pr as b,Qr as x,R as S,Ri as C,Sn as w,Sr as T,St as E,Ti as D,Ur as O,Vi as k,Vr as A,Xr as j,Xt as M,Yr as N,Yt as P,Zr as F,_i as ee,an as I,d as te,dn as L,ei as R,fi as ne,gi as z,gn as re,ht as ie,i as B,jr as V,kt as ae,l as H,li as U,mi as oe,mn as W,mt as G,o as K,oi as q,pn as se,q as ce,qr as le,qt as ue,ri as J,s as de,si as fe,ti as Y,tt as pe,ui as me,un as X,ut as Z,vi as Q,wn as he,yn as ge}from"./index-C3UUXGkC.js";import{_ as _e,i as ve,n as $,r as ye,t as be}from"./Add-OzlG6lwn.js";import{t as xe}from"./_plugin-vue_export-helper-BDNMzG2s.js";var Se=`Expected a function`;function Ce(e,t,n){var r=!0,i=!0;if(typeof e!=`function`)throw TypeError(Se);return T(n)&&(r=`leading`in n?!!n.leading:r,i=`trailing`in n?!!n.trailing:i),_e(e,t,{leading:r,maxWait:t,trailing:i})}var we=G(`.v-x-scroll`,{overflow:`auto`,scrollbarWidth:`none`},[G(`&::-webkit-scrollbar`,{width:0,height:0})]),Te=J({name:`XScroll`,props:{disabled:Boolean,onScroll:Function},setup(){let e=h(null);function t(e){e.currentTarget.offsetWidth<e.currentTarget.scrollWidth&&e.deltaY!==0&&(e.currentTarget.scrollLeft+=e.deltaY+e.deltaX,e.preventDefault())}let n=re();return we.mount({id:`vueuc/x-scroll`,head:!0,anchorMetaName:ie,ssr:n}),Object.assign({selfRef:e,handleWheel:t},{scrollTo(...t){var n;(n=e.value)==null||n.scrollTo(...t)}})},render(){return q(`div`,{ref:`selfRef`,onScroll:this.onScroll,onWheel:this.disabled?void 0:this.handleWheel,class:`v-x-scroll`},this.$slots)}}),Ee=J({name:`ChevronLeft`,render(){return(()=>{let e=X(`dfe229c2639b2082`);return e[0]||=N(`svg`,{viewBox:`0 0 16 16`,fill:`none`,xmlns:`http://www.w3.org/2000/svg`},[N(`path`,{d:`M10.3536 3.14645C10.5488 3.34171 10.5488 3.65829 10.3536 3.85355L6.20711 8L10.3536 12.1464C10.5488 12.3417 10.5488 12.6583 10.3536 12.8536C10.1583 13.0488 9.84171 13.0488 9.64645 12.8536L5.14645 8.35355C4.95118 8.15829 4.95118 7.84171 5.14645 7.64645L9.64645 3.14645C9.84171 2.95118 10.1583 2.95118 10.3536 3.14645Z`,fill:`currentColor`})],-1)})()}}),De=w(`n-tabs`),Oe={tab:[String,Number,Object,Function],name:{type:[String,Number],required:!0},disabled:Boolean,displayDirective:{type:String,default:`if`},closable:{type:Boolean,default:void 0},tabProps:Object,label:[String,Number,Object,Function]};J({__TAB_PANE__:!0,name:`TabPane`,alias:[`TabPanel`],props:Oe,slots:Object,setup(e){let t=fe(De,null);return t||he(`tab-pane`,"`n-tab-pane` must be placed inside `n-tabs`."),{style:t.paneStyleRef,class:t.paneClassRef,mergedClsPrefix:t.mergedClsPrefixRef}},render(){return z(),x(`div`,{class:L([`${this.mergedClsPrefix}-tab-pane`,this.class]),style:r(this.style)},[W(()=>this.$slots.default?.())],6)}});var ke=[`data-name`,`data-disabled`],Ae={internalLeftPadded:Boolean,internalAddable:Boolean,internalCreatedByPane:Boolean,...e(Oe,[`displayDirective`])},je=J({__TAB__:!0,inheritAttrs:!1,name:`Tab`,props:Ae,setup(e){let{mergedClsPrefixRef:t,valueRef:n,typeRef:r,closableRef:i,tabStyleRef:a,addTabStyleRef:o,tabClassRef:s,addTabClassRef:c,tabChangeIdRef:l,onBeforeLeaveRef:u,triggerRef:f,handleAdd:p,activateTab:m,handleClose:h}=fe(De);return{trigger:f,mergedClosable:d(()=>{if(e.internalAddable)return!1;let{closable:t}=e;return t===void 0?i.value:t}),style:a,addStyle:o,tabClass:s,addTabClass:c,clsPrefix:t,value:n,type:r,handleClose(t){t.stopPropagation(),e.disabled||h(e.name)},activateTab(){if(e.disabled)return;if(e.internalAddable){p();return}let{name:t}=e,r=++l.id;if(t!==n.value){let{value:i}=u;i?Promise.resolve(i(e.name,n.value)).then(e=>{e&&l.id===r&&m(t)}):m(t)}}}},render(){let{internalAddable:e,clsPrefix:t,name:n,disabled:r,label:i,tab:a,value:o,mergedClosable:s,trigger:c,$slots:{default:l}}=this,u=i??a;return z(),x(`div`,{class:L(`${t}-tabs-tab-wrapper`)},[this.internalLeftPadded?(z(),x(`div`,{key:0,class:L(`${t}-tabs-tab-pad`)},null,2)):W(()=>null),(z(),x(`div`,U({key:n,"data-name":n,"data-disabled":r?!0:void 0},U({class:[`${t}-tabs-tab`,o===n&&`${t}-tabs-tab--active`,r&&`${t}-tabs-tab--disabled`,s&&`${t}-tabs-tab--closable`,e&&`${t}-tabs-tab--addable`,e?this.addTabClass:this.tabClass],onClick:c===`click`?this.activateTab:void 0,onMouseenter:c===`hover`?this.activateTab:void 0,style:e?this.addStyle:this.style},this.internalCreatedByPane?this.tabProps||{}:this.$attrs)),[N(`span`,{class:L(`${t}-tabs-tab__label`)},[e?(z(),x(f,{key:0},[N(`div`,{class:L(`${t}-tabs-tab__height-placeholder`)},`\xA0`,2),(z(),j(ue,{clsPrefix:t},{default:()=>(z(),j(be))},1032,[`clsPrefix`]))],64)):(z(),x(f,{key:1},[l?(z(),x(f,{key:0},[W(()=>l())],64)):(z(),x(f,{key:1},[typeof u==`object`?(z(),x(f,{key:0},[W(()=>u)],64)):(z(),x(f,{key:1},[W(()=>ce(u??n))],64))],64))],64))],2),s&&this.type===`card`?(z(),j(pe,{key:0,clsPrefix:t,class:L(`${t}-tabs-tab__close`),onClick:this.handleClose,disabled:r},null,8,[`clsPrefix`,`class`,`onClick`,`disabled`])):W(()=>null)],16,ke))],2)}}),Me=V(`tabs`,`
 box-sizing: border-box;
 width: 100%;
 display: flex;
 flex-direction: column;
 transition:
 background-color .3s var(--n-bezier),
 border-color .3s var(--n-bezier);
`,[t(`&.transition-disabled`,[V(`tabs-tab`,`
 transition: none !important;
 `),V(`tabs-nav-scroll-content`,`
 transition: none !important;
 `),V(`tabs-tab-pad`,`
 transition: none !important;
 `)]),_(`segment-type`,[V(`tabs-rail`,[t(`&.transition-disabled`,[V(`tabs-capsule`,`
 transition: none;
 `)])])]),_(`top`,[V(`tab-pane`,`
 padding: var(--n-pane-padding-top) var(--n-pane-padding-right) var(--n-pane-padding-bottom) var(--n-pane-padding-left);
 `)]),_(`left`,[V(`tab-pane`,`
 padding: var(--n-pane-padding-right) var(--n-pane-padding-bottom) var(--n-pane-padding-left) var(--n-pane-padding-top);
 `)]),_(`left, right`,`
 flex-direction: row;
 `,[V(`tabs-bar`,`
 width: 2px;
 right: 0;
 transition:
 top .2s var(--n-bezier),
 max-height .2s var(--n-bezier),
 background-color .3s var(--n-bezier);
 `),V(`tabs-tab`,`
 padding: var(--n-tab-padding-vertical); 
 `)]),_(`right`,`
 flex-direction: row-reverse;
 `,[V(`tab-pane`,`
 padding: var(--n-pane-padding-left) var(--n-pane-padding-top) var(--n-pane-padding-right) var(--n-pane-padding-bottom);
 `),V(`tabs-bar`,`
 left: 0;
 `)]),_(`bottom`,`
 flex-direction: column-reverse;
 justify-content: flex-end;
 `,[V(`tab-pane`,`
 padding: var(--n-pane-padding-bottom) var(--n-pane-padding-right) var(--n-pane-padding-top) var(--n-pane-padding-left);
 `),V(`tabs-bar`,`
 top: 0;
 `)]),V(`tabs-rail`,`
 position: relative;
 padding: 3px;
 border-radius: var(--n-tab-border-radius);
 width: 100%;
 background-color: var(--n-color-segment);
 transition: background-color .3s var(--n-bezier);
 display: flex;
 align-items: center;
 `,[V(`tabs-capsule`,`
 border-radius: var(--n-tab-border-radius);
 position: absolute;
 left: 0;
 top: 0;
 pointer-events: none;
 background-color: var(--n-tab-color-segment);
 box-shadow: 0 1px 3px 0 rgba(0, 0, 0, .08);
 transition: transform 0.3s var(--n-bezier);
 `),V(`tabs-tab-wrapper`,`
 flex-basis: 0;
 flex-grow: 1;
 display: flex;
 align-items: center;
 justify-content: center;
 `,[V(`tabs-tab`,`
 overflow: hidden;
 border-radius: var(--n-tab-border-radius);
 width: 100%;
 display: flex;
 align-items: center;
 justify-content: center;
 `,[_(`active`,`
 font-weight: var(--n-font-weight-strong);
 color: var(--n-tab-text-color-active);
 `),t(`&:hover`,`
 color: var(--n-tab-text-color-hover);
 `)])])]),_(`flex`,[V(`tabs-nav`,`
 width: 100%;
 position: relative;
 `,[V(`tabs-wrapper`,`
 width: 100%;
 `,[V(`tabs-tab`,`
 margin-right: 0;
 `)])])]),V(`tabs-nav`,`
 box-sizing: border-box;
 line-height: 1.5;
 display: flex;
 transition: border-color .3s var(--n-bezier);
 `,[g(`prefix, suffix`,`
 display: flex;
 align-items: center;
 `),g(`prefix`,`padding-right: 16px;`),g(`suffix`,`padding-left: 16px;`)]),_(`top, bottom`,[t(`>`,[V(`tabs-nav`,[V(`tabs-nav-scroll-wrapper`,[t(`&::before`,`
 top: 0;
 bottom: 0;
 left: 0;
 width: 20px;
 `),t(`&::after`,`
 top: 0;
 bottom: 0;
 right: 0;
 width: 20px;
 `),_(`shadow-start`,[t(`&::before`,`
 box-shadow: inset 10px 0 8px -8px rgba(0, 0, 0, .12);
 `)]),_(`shadow-end`,[t(`&::after`,`
 box-shadow: inset -10px 0 8px -8px rgba(0, 0, 0, .12);
 `)])])])])]),_(`left, right`,[V(`tabs-nav-scroll-content`,`
 flex-direction: column;
 `),t(`>`,[V(`tabs-nav`,[V(`tabs-nav-scroll-wrapper`,[t(`&::before`,`
 top: 0;
 left: 0;
 right: 0;
 height: 20px;
 `),t(`&::after`,`
 bottom: 0;
 left: 0;
 right: 0;
 height: 20px;
 `),_(`shadow-start`,[t(`&::before`,`
 box-shadow: inset 0 10px 8px -8px rgba(0, 0, 0, .12);
 `)]),_(`shadow-end`,[t(`&::after`,`
 box-shadow: inset 0 -10px 8px -8px rgba(0, 0, 0, .12);
 `)])])])])]),V(`tabs-nav-scroll-wrapper`,`
 flex: 1;
 position: relative;
 overflow: hidden;
 `,[V(`tabs-nav-y-scroll`,`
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
 `)])]),V(`tabs-nav-scroll-content`,`
 display: flex;
 position: relative;
 min-width: 100%;
 min-height: 100%;
 width: fit-content;
 box-sizing: border-box;
 `),V(`tabs-wrapper`,`
 display: inline-flex;
 flex-wrap: nowrap;
 position: relative;
 `),V(`tabs-tab-wrapper`,`
 display: flex;
 flex-wrap: nowrap;
 flex-shrink: 0;
 flex-grow: 0;
 `),V(`tabs-tab`,`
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
 `,[_(`disabled`,{cursor:`not-allowed`}),g(`close`,`
 margin-inline-start: 6px;
 transition:
 background-color .3s var(--n-bezier),
 color .3s var(--n-bezier);
 `),g(`label`,`
 display: flex;
 align-items: center;
 z-index: 1;
 `)]),V(`tabs-bar`,`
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
 `),_(`disabled`,`
 background-color: var(--n-tab-text-color-disabled)
 `)]),V(`tabs-pane-wrapper`,`
 position: relative;
 overflow: hidden;
 transition: max-height .2s var(--n-bezier);
 `),V(`tab-pane`,`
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
 `)]),V(`tabs-tab-pad`,`
 box-sizing: border-box;
 width: var(--n-tab-gap);
 flex-grow: 0;
 flex-shrink: 0;
 `),_(`line-type, bar-type`,[V(`tabs-tab`,`
 font-weight: var(--n-tab-font-weight);
 box-sizing: border-box;
 vertical-align: bottom;
 `,[t(`&:hover`,{color:`var(--n-tab-text-color-hover)`}),_(`active`,`
 color: var(--n-tab-text-color-active);
 font-weight: var(--n-tab-font-weight-active);
 `),_(`disabled`,{color:`var(--n-tab-text-color-disabled)`})])]),V(`tabs-nav`,[g(`prefix, suffix`,`
 border-color: var(--n-tab-border-color);
 `),V(`tabs-nav-scroll-content`,`
 border-color: var(--n-tab-border-color);
 `),_(`line-type`,[_(`top`,[g(`prefix, suffix`,`
 border-bottom: 1px solid var(--n-tab-border-color);
 `),V(`tabs-nav-scroll-content`,`
 border-bottom: 1px solid var(--n-tab-border-color);
 `),V(`tabs-bar`,`
 bottom: -1px;
 `)]),_(`left`,[g(`prefix, suffix`,`
 border-right: 1px solid var(--n-tab-border-color);
 `),V(`tabs-nav-scroll-content`,`
 border-right: 1px solid var(--n-tab-border-color);
 `),V(`tabs-bar`,`
 right: -1px;
 `)]),_(`right`,[g(`prefix, suffix`,`
 border-left: 1px solid var(--n-tab-border-color);
 `),V(`tabs-nav-scroll-content`,`
 border-left: 1px solid var(--n-tab-border-color);
 `),V(`tabs-bar`,`
 left: -1px;
 `)]),_(`bottom`,[g(`prefix, suffix`,`
 border-top: 1px solid var(--n-tab-border-color);
 `),V(`tabs-nav-scroll-content`,`
 border-top: 1px solid var(--n-tab-border-color);
 `),V(`tabs-bar`,`
 top: -1px;
 `)]),g(`prefix, suffix`,`
 transition: border-color .3s var(--n-bezier);
 `),V(`tabs-nav-scroll-content`,`
 transition: border-color .3s var(--n-bezier);
 `),V(`tabs-bar`,`
 border-radius: 0;
 `)]),_(`card-type`,[g(`prefix, suffix`,`
 transition: border-color .3s var(--n-bezier);
 `),V(`tabs-pad`,`
 flex-grow: 1;
 transition: border-color .3s var(--n-bezier);
 `),V(`tabs-tab-pad`,`
 transition: border-color .3s var(--n-bezier);
 `),V(`tabs-tab`,`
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
 `,[_(`addable`,`
 padding-left: 8px;
 padding-right: 8px;
 font-size: 16px;
 justify-content: center;
 `,[g(`height-placeholder`,`
 width: 0;
 font-size: var(--n-tab-font-size);
 `),b(`disabled`,[t(`&:hover`,`
 color: var(--n-tab-text-color-hover);
 `)])]),_(`closable`,`padding-inline-end: 8px;`),_(`active`,`
 background-color: #0000;
 font-weight: var(--n-tab-font-weight-active);
 color: var(--n-tab-text-color-active);
 `),_(`disabled`,`color: var(--n-tab-text-color-disabled);`)])]),_(`left, right`,`
 flex-direction: column; 
 `,[g(`prefix, suffix`,`
 padding: var(--n-tab-padding-vertical);
 `),V(`tabs-wrapper`,`
 flex-direction: column;
 `),V(`tabs-tab-wrapper`,`
 flex-direction: column;
 `,[V(`tabs-tab-pad`,`
 height: var(--n-tab-gap-vertical);
 width: 100%;
 `)])]),_(`top`,[_(`card-type`,[V(`tabs-scroll-padding`,`border-bottom: 1px solid var(--n-tab-border-color);`),g(`prefix, suffix`,`
 border-bottom: 1px solid var(--n-tab-border-color);
 `),V(`tabs-tab`,`
 border-top-left-radius: var(--n-tab-border-radius);
 border-top-right-radius: var(--n-tab-border-radius);
 `,[_(`active`,`
 border-bottom: 1px solid #0000;
 `)]),V(`tabs-tab-pad`,`
 border-bottom: 1px solid var(--n-tab-border-color);
 `),V(`tabs-pad`,`
 border-bottom: 1px solid var(--n-tab-border-color);
 `)])]),_(`left`,[_(`card-type`,[V(`tabs-scroll-padding`,`border-right: 1px solid var(--n-tab-border-color);`),g(`prefix, suffix`,`
 border-right: 1px solid var(--n-tab-border-color);
 `),V(`tabs-tab`,`
 border-top-left-radius: var(--n-tab-border-radius);
 border-bottom-left-radius: var(--n-tab-border-radius);
 `,[_(`active`,`
 border-right: 1px solid #0000;
 `)]),V(`tabs-tab-pad`,`
 border-right: 1px solid var(--n-tab-border-color);
 `),V(`tabs-pad`,`
 border-right: 1px solid var(--n-tab-border-color);
 `)])]),_(`right`,[_(`card-type`,[V(`tabs-scroll-padding`,`border-left: 1px solid var(--n-tab-border-color);`),g(`prefix, suffix`,`
 border-left: 1px solid var(--n-tab-border-color);
 `),V(`tabs-tab`,`
 border-top-right-radius: var(--n-tab-border-radius);
 border-bottom-right-radius: var(--n-tab-border-radius);
 `,[_(`active`,`
 border-left: 1px solid #0000;
 `)]),V(`tabs-tab-pad`,`
 border-left: 1px solid var(--n-tab-border-color);
 `),V(`tabs-pad`,`
 border-left: 1px solid var(--n-tab-border-color);
 `)])]),_(`bottom`,[_(`card-type`,[V(`tabs-scroll-padding`,`border-top: 1px solid var(--n-tab-border-color);`),g(`prefix, suffix`,`
 border-top: 1px solid var(--n-tab-border-color);
 `),V(`tabs-tab`,`
 border-bottom-left-radius: var(--n-tab-border-radius);
 border-bottom-right-radius: var(--n-tab-border-radius);
 `,[_(`active`,`
 border-top: 1px solid #0000;
 `)]),V(`tabs-tab-pad`,`
 border-top: 1px solid var(--n-tab-border-color);
 `),V(`tabs-pad`,`
 border-top: 1px solid var(--n-tab-border-color);
 `)])])]),V(`tabs-scroll-button`,[_(`start`,`
 padding-left: 10px;
 padding-right: 6px;
 `),_(`end`,`
 padding-right: 10px;
 padding-left: 6px;
 `),_(`up`,`
 padding-bottom: 10px;
 `),_(`down`,`
 padding-top: 10px;
 `)])]),Ne=J({name:`TabsButton`,props:{type:{type:String,default:`next`},mergedClsPrefix:{type:String,required:!0},vertical:Boolean,disabled:Boolean,rtl:Boolean,theme:Object,themeOverrides:Object,onClick:Function},setup(e){return{handleClick:()=>{e.disabled||e.onClick?.(e.type)}}},render(){let{mergedClsPrefix:e,disabled:t,type:n,vertical:i,rtl:a,theme:o,themeOverrides:s,handleClick:c}=this,l=n===`next`,u=i?l:a?!l:l;return z(),j(S,{text:!0,disabled:t,size:`small`,theme:o,themeOverrides:s,onClick:c,class:L([`${e}-tabs-scroll-button`,!i&&n===`prev`&&`${e}-tabs-scroll-button--start`,!i&&n===`next`&&`${e}-tabs-scroll-button--end`,i&&n===`prev`&&`${e}-tabs-scroll-button--up`,i&&n===`next`&&`${e}-tabs-scroll-button--down`])},{icon:()=>(z(),j(ue,{clsPrefix:e,style:r(i?{transform:`rotate(90deg)`}:void 0)},{default:()=>u?(z(),j(p,{key:1})):(z(),j(Ee,{key:2}))},1032,[`clsPrefix`,`style`]))},1032,[`disabled`,`theme`,`themeOverrides`,`onClick`,`class`])}}),Pe=Ce,Fe={...P.props,value:[String,Number],defaultValue:[String,Number],trigger:{type:String,default:`click`},type:{type:String,default:`bar`},closable:Boolean,justifyContent:String,size:String,placement:{type:String,default:`top`},tabStyle:[String,Object],tabClass:String,addTabStyle:[String,Object],addTabClass:String,barWidth:Number,paneClass:String,paneStyle:[String,Object],paneWrapperClass:String,paneWrapperStyle:[String,Object],addable:[Boolean,Object],tabsPadding:{type:Number,default:0},animated:Boolean,onBeforeLeave:Function,onAdd:Function,"onUpdate:value":[Function,Array],onUpdateValue:[Function,Array],onClose:[Function,Array],labelSize:String,activeName:[String,Number],onActiveNameChange:[Function,Array],showScrollButton:Boolean,centerActiveTab:Boolean},Ie=J({name:`Tabs`,props:Fe,slots:Object,setup(e,{slots:t}){let{mergedClsPrefixRef:r,inlineThemeDisabled:i,mergedComponentPropsRef:o,mergedRtlRef:f}=ge(e),p=E(`Tabs`,f,r),m=d(()=>{let{placement:t}=e;return t===`start`?p?.value?`right`:`left`:t===`end`?p?.value?`left`:`right`:t}),g=P(`Tabs`,`-tabs`,Me,te,e,r),_=h(null),y=h(null),b=h(null),x=h(null),S=h(null),C=h(null),w=h(null),T=h(!0),O=h(!0),k=v(e,[`labelSize`,`size`]),A=d(()=>k.value?k.value:o?.value?.Tabs?.size||`medium`),j=v(e,[`activeName`,`value`]),N=h(j.value??e.defaultValue??(t.default?ae(t.default())[0]?.props?.name:null)),F=c(j,N),L={id:0},R=d(()=>{if(e.justifyContent&&e.type!==`card`)return{display:`flex`,justifyContent:e.justifyContent}});D(F,()=>{L.id=0,B(),me(()=>{H()})});function ne(){let{value:e}=F;return e===null?null:_.value?.querySelector(`[data-name="${e}"]`)}function z(t){if(e.type===`card`)return;let{value:n}=b;if(!n)return;let i=n.style.opacity===`0`;if(t){let a=`${r.value}-tabs-bar--disabled`,{barWidth:o}=e,s=m.value;if(t.dataset.disabled===`true`?n.classList.add(a):n.classList.remove(a),[`top`,`bottom`].includes(s)){if(ie([`top`,`maxHeight`,`height`]),typeof o==`number`&&t.offsetWidth>=o){let e=Math.floor((t.offsetWidth-o)/2)+t.offsetLeft;n.style.left=`${e}px`,n.style.maxWidth=`${o}px`}else n.style.left=`${t.offsetLeft}px`,n.style.maxWidth=`${t.offsetWidth}px`;n.style.width=`8192px`,i&&(n.style.transition=`none`),n.offsetWidth,i&&(n.style.transition=``,n.style.opacity=`1`)}else{if(ie([`left`,`maxWidth`,`width`]),typeof o==`number`&&t.offsetHeight>=o){let e=Math.floor((t.offsetHeight-o)/2)+t.offsetTop;n.style.top=`${e}px`,n.style.maxHeight=`${o}px`}else n.style.top=`${t.offsetTop}px`,n.style.maxHeight=`${t.offsetHeight}px`;n.style.height=`8192px`,i&&(n.style.transition=`none`),n.offsetHeight,i&&(n.style.transition=``,n.style.opacity=`1`)}}}function re(){if(e.type===`card`)return;let{value:t}=b;t&&(t.style.opacity=`0`)}function ie(e){let{value:t}=b;if(t)for(let n of e)t.style[n]=``}function B(){if(e.type===`card`)return;let t=ne();t?z(t):re()}function V(e,t,n,r){let i=e.getBoundingClientRect(),a=t.getBoundingClientRect(),o=n?`left`:`top`,s=n?`right`:`bottom`,c=0;r?c=(a[o]+a[s])/2-(i[o]+i[s])/2:a[o]<i[o]?c=a[o]-i[o]:a[s]>i[s]&&(c=a[s]-i[s]),c!==0&&e.scrollBy({[o]:c,behavior:`smooth`})}function H(){let t=[`top`,`bottom`].includes(m.value),n=ne();if(n){if(t){let r=C.value?.$el;if(!r)return;V(r,n,t,e.centerActiveTab)}else{let{value:r}=w;if(!r)return;V(r,n,t,e.centerActiveTab)}}}let U=h(null),W=0,G=null;function K(e){let t=U.value;if(t){W=e.getBoundingClientRect().height;let n=`${W}px`,r=()=>{t.style.height=n,t.style.maxHeight=n};G?(r(),G(),G=null):G=r}}function q(e){let t=U.value;if(t){let n=e.getBoundingClientRect().height,r=()=>{document.body.offsetHeight,t.style.maxHeight=`${n}px`,t.style.height=`${Math.max(W,n)}px`};G?(G(),G=null,r()):G=r}}function se(){let t=U.value;if(t){t.style.maxHeight=``,t.style.height=``;let{paneWrapperStyle:n}=e;if(typeof n==`string`)t.style.cssText=n;else if(n){let{maxHeight:e,height:r}=n;e!==void 0&&(t.style.maxHeight=e),r!==void 0&&(t.style.height=r)}}}let ce={value:[]},le=h(`next`);function ue(e){let t=F.value,n=`next`;for(let r of ce.value){if(r===t)break;if(r===e){n=`prev`;break}}le.value=n,J(e)}function J(t){let{onActiveNameChange:r,onUpdateValue:i,"onUpdate:value":a}=e;r&&n(r,t),i&&n(i,t),a&&n(a,t),N.value=t}function de(t){let{onClose:r}=e;r&&n(r,t)}function fe(e){if([`top`,`bottom`].includes(m.value)){let{value:t}=C;if(!t)return;let n=t.$el;if(!n)return;let r=n.offsetWidth,i=!!p?.value,a=e===`next`?r:-r;n.scrollBy({left:i?-a:a,behavior:`smooth`})}else{let{value:t}=w;if(!t)return;let n=t.offsetHeight,r=e===`next`?t.scrollTop+n:t.scrollTop-n;t.scrollTo({top:r,left:0,behavior:`smooth`})}}let Y=!0;function pe(){let{value:e}=b;if(!e)return;Y&&=!1;let t=`transition-disabled`;e.classList.add(t),B(),e.classList.remove(t)}let X=h(null);function Z({transitionDisabled:e}){let t=_.value;if(!t)return;e&&t.classList.add(`transition-disabled`);let n=ne();n&&X.value&&(X.value.style.width=`${n.offsetWidth}px`,X.value.style.height=`${n.offsetHeight}px`,X.value.style.transform=`translate(${n.offsetLeft}px, ${n.offsetTop}px)`,e&&X.value.offsetWidth),e&&t.classList.remove(`transition-disabled`)}D([F],()=>{e.type===`segment`&&me(()=>{Z({transitionDisabled:!1})})}),oe(()=>{e.type===`segment`&&Z({transitionDisabled:!0})});let Q=0;function he(t){if(t.contentRect.width===0&&t.contentRect.height===0||Q===t.contentRect.width)return;Q=t.contentRect.width;let{type:n}=e;(n===`line`||n===`bar`)&&(Y||e.justifyContent?.startsWith(`space`))&&pe(),n!==`segment`&&we(Ce())}let _e=Pe(he,64);function ve(){let{type:t}=e;t===`line`||t===`bar`?pe():t===`segment`&&Z({transitionDisabled:!0})}D([()=>e.justifyContent,()=>e.size],()=>{me(()=>{(e.type===`line`||e.type===`bar`)&&pe()})}),D([m,()=>p?.value],()=>{me(()=>{ve(),we(Ce(),{instantly:!0})})}),D(()=>e.type,()=>{me(()=>{let e=y.value;e&&(e.classList.add(`transition-disabled`),ve(),e.offsetWidth,e.classList.remove(`transition-disabled`))})});let $=h(!1);function ye(e){let{target:t,contentRect:{width:n,height:r}}=e,i=t.parentElement.parentElement.offsetWidth,a=t.parentElement.parentElement.offsetHeight,o=m.value;if(!$.value)o===`top`||o===`bottom`?i<n&&($.value=!0):a<r&&($.value=!0);else{let{value:e}=S;if(!e)return;o===`top`||o===`bottom`?i-n>e.$el.offsetWidth&&($.value=!1):a-r>e.$el.offsetHeight&&($.value=!1)}we(C.value?.$el||null)}let be=Pe(ye,64);function xe(){let{onAdd:t}=e;t&&t()}let Se=h(!1);function Ce(){let e=m.value;return(e===`top`||e===`bottom`?C.value?.$el:w.value)||null}function we(e,t={instantly:!1}){if(!e)return;let n=t.instantly?x.value:null;n&&n.classList.add(`transition-disabled`);let r=m.value;if(r===`top`||r===`bottom`){let{scrollLeft:t,scrollWidth:n,offsetWidth:r}=e,i=Math.abs(t);T.value=i<=1,O.value=i+r>=n-1,Se.value=r<n-1}else{let{scrollTop:t,scrollHeight:n,offsetHeight:r}=e;T.value=t<=1,O.value=t+r>=n-1,Se.value=r<n-1}n&&(n.offsetWidth,n.classList.remove(`transition-disabled`))}let Te=Pe(e=>{we(e.target)},64);ee(De,{triggerRef:l(e,`trigger`),tabStyleRef:l(e,`tabStyle`),tabClassRef:l(e,`tabClass`),addTabStyleRef:l(e,`addTabStyle`),addTabClassRef:l(e,`addTabClass`),paneClassRef:l(e,`paneClass`),paneStyleRef:l(e,`paneStyle`),mergedClsPrefixRef:r,typeRef:l(e,`type`),closableRef:l(e,`closable`),valueRef:F,tabChangeIdRef:L,onBeforeLeaveRef:l(e,`onBeforeLeave`),activateTab:ue,handleClose:de,handleAdd:xe}),u(()=>{B(),H()}),a(()=>{let{value:e}=x;if(!e)return;let{value:t}=r,n=`${t}-tabs-nav-scroll-wrapper--shadow-start`,i=`${t}-tabs-nav-scroll-wrapper--shadow-end`;T.value?e.classList.remove(n):e.classList.add(n),O.value?e.classList.remove(i):e.classList.add(i)});let Ee={syncBarPosition:()=>{B()},scrollToCurrentTab:()=>{H()}},Oe=()=>{Z({transitionDisabled:!0})},ke=d(()=>{let{value:t}=A,{type:n}=e,r=`${t}${{card:`Card`,bar:`Bar`,line:`Line`,segment:`Segment`}[n]}`,{self:{barColor:i,closeIconColor:a,closeIconColorHover:o,closeIconColorPressed:c,tabColor:l,tabBorderColor:u,paneTextColor:d,tabFontWeight:f,tabBorderRadius:p,tabFontWeightActive:m,colorSegment:h,fontWeightStrong:_,tabColorSegment:v,closeSize:y,closeIconSize:b,closeColorHover:x,closeColorPressed:S,closeBorderRadius:C,[s(`panePadding`,t)]:w,[s(`tabPadding`,r)]:T,[s(`tabPaddingVertical`,r)]:E,[s(`tabGap`,r)]:D,[s(`tabGap`,`${r}Vertical`)]:O,[s(`tabTextColor`,n)]:k,[s(`tabTextColorActive`,n)]:j,[s(`tabTextColorHover`,n)]:M,[s(`tabTextColorDisabled`,n)]:N,[s(`tabFontSize`,t)]:P},common:{cubicBezierEaseInOut:F}}=g.value;return{"--n-bezier":F,"--n-color-segment":h,"--n-bar-color":i,"--n-tab-font-size":P,"--n-tab-text-color":k,"--n-tab-text-color-active":j,"--n-tab-text-color-disabled":N,"--n-tab-text-color-hover":M,"--n-pane-text-color":d,"--n-tab-border-color":u,"--n-tab-border-radius":p,"--n-close-size":y,"--n-close-icon-size":b,"--n-close-color-hover":x,"--n-close-color-pressed":S,"--n-close-border-radius":C,"--n-close-icon-color":a,"--n-close-icon-color-hover":o,"--n-close-icon-color-pressed":c,"--n-tab-color":l,"--n-tab-font-weight":f,"--n-tab-font-weight-active":m,"--n-tab-padding":T,"--n-tab-padding-vertical":E,"--n-tab-gap":D,"--n-tab-gap-vertical":O,"--n-pane-padding-left":I(w,`left`),"--n-pane-padding-right":I(w,`right`),"--n-pane-padding-top":I(w,`top`),"--n-pane-padding-bottom":I(w,`bottom`),"--n-font-weight-strong":_,"--n-tab-color-segment":v}}),Ae=i?M(`tabs`,d(()=>`${A.value[0]}${e.type[0]}`),ke,e):void 0;return{mergedClsPrefix:r,mergedValue:F,renderedNames:new Set,segmentCapsuleElRef:X,tabsPaneWrapperRef:U,tabsElRef:_,selfElRef:y,barElRef:b,addTabInstRef:S,xScrollInstRef:C,scrollWrapperElRef:x,addTabFixed:$,tabWrapperStyle:R,handleNavResize:_e,mergedSize:A,handleScroll:Te,handleTabsResize:be,cssVars:i?void 0:ke,themeClass:Ae?.themeClass,animationDirection:le,renderNameListRef:ce,yScrollElRef:w,handleSegmentResize:Oe,onAnimationBeforeLeave:K,onAnimationEnter:q,onAnimationAfterEnter:se,onRender:Ae?.onRender,startReachedRef:T,endReachedRef:O,isOverflow:Se,handleButtonClick:fe,mergedTheme:g,rtlEnabled:p,mergedPlacement:m,...Ee}},render(){let{mergedClsPrefix:e,type:t,mergedPlacement:n,addTabFixed:i,addable:a,mergedSize:s,renderNameListRef:c,onRender:l,paneWrapperClass:u,paneWrapperStyle:d,startReachedRef:p,endReachedRef:m,isOverflow:h,showScrollButton:g,handleButtonClick:_,mergedTheme:v,rtlEnabled:y,$slots:{default:b,prefix:S,suffix:C}}=this;l?.();let w=b?ae(b()).filter(e=>e.type.__TAB_PANE__===!0):[],T=b?ae(b()).filter(e=>e.type.__TAB__===!0):[],E=!T.length,D=t===`card`,O=t===`segment`,k=!D&&!O&&this.justifyContent;c.value=[];let A=()=>{let t=(z(),x(`div`,{style:r(this.tabWrapperStyle),class:L(`${e}-tabs-wrapper`)},[k?W(()=>null):(z(),x(`div`,{key:1,class:L(`${e}-tabs-scroll-padding`),style:r(n===`top`||n===`bottom`?{width:`${this.tabsPadding}px`}:{height:`${this.tabsPadding}px`})},null,6)),E?(z(),x(f,{key:2},[W(()=>w.map((e,t)=>(c.value.push(e.props.name),Be((z(),j(je,U(e.props,{internalCreatedByPane:!0,internalLeftPadded:t!==0&&(!k||k===`center`||k===`start`||k===`end`)}),se(e.children?{default:e.children.tab}:void 0),1040,[`internalLeftPadded`]))))))],64)):(z(),x(f,{key:3},[W(()=>T.map((e,t)=>(c.value.push(e.props.name),Be(t!==0&&!k?ze(e):e))))],64)),!i&&a&&D?(z(),x(f,{key:4},[W(()=>Re(a,(E?w.length:T.length)!==0))],64)):W(()=>null),k?W(()=>null):(z(),x(`div`,{key:7,class:L(`${e}-tabs-scroll-padding`),style:r({width:`${this.tabsPadding}px`})},null,6)),D?W(()=>null):(z(),x(`div`,{key:9,ref:`barElRef`,class:L(`${e}-tabs-bar`)},null,2))],6));return z(),x(`div`,{ref:`tabsElRef`,class:L(`${e}-tabs-nav-scroll-content`)},[D&&a?(z(),j(Z,{key:0,onResize:this.handleTabsResize},{default:()=>t},1032,[`onResize`])):(z(),x(f,{key:1},[W(()=>t)],64)),D?(z(),x(`div`,{key:2,class:L(`${e}-tabs-pad`)},null,2)):W(()=>null)],2)},M=O?`top`:n;return z(),x(`div`,{ref:`selfElRef`,class:L([`${e}-tabs`,this.themeClass,`${e}-tabs--${t}-type`,`${e}-tabs--${s}-size`,k&&`${e}-tabs--flex`,`${e}-tabs--${M}`,y&&`${e}-tabs--rtl`]),style:r(this.cssVars)},[N(`div`,{class:L([`${e}-tabs-nav--${t}-type`,`${e}-tabs-nav--${M}`,`${e}-tabs-nav`])},[W(()=>o(S,t=>t&&(z(),x(`div`,{class:L(`${e}-tabs-nav__prefix`)},[W(()=>t)],2)))),O?(z(),j(Z,{key:0,onResize:this.handleSegmentResize},{default:()=>(z(),x(`div`,{class:L(`${e}-tabs-rail`),ref:`tabsElRef`},[N(`div`,{class:L(`${e}-tabs-capsule`),ref:`segmentCapsuleElRef`},[N(`div`,{class:L(`${e}-tabs-wrapper`)},[N(`div`,{class:L(`${e}-tabs-tab`)},null,2)],2)],2),E?(z(),x(f,{key:0},[W(()=>w.map((e,t)=>(c.value.push(e.props.name),z(),j(je,U(e.props,{internalCreatedByPane:!0,internalLeftPadded:t!==0}),se(e.children?{default:e.children.tab}:void 0),1040,[`internalLeftPadded`]))))],64)):(z(),x(f,{key:1},[W(()=>T.map((e,t)=>(c.value.push(e.props.name),t===0?e:ze(e))))],64))],2))},1032,[`onResize`])):(z(),x(f,{key:1},[W(()=>g&&h&&(z(),j(Ne,{mergedClsPrefix:e,type:`prev`,vertical:M===`left`||M===`right`,disabled:p,rtl:!!y,theme:v.peers.Button,themeOverrides:v.peerOverrides.Button,onClick:_},null,8,[`mergedClsPrefix`,`vertical`,`disabled`,`rtl`,`theme`,`themeOverrides`,`onClick`]))),(z(),j(Z,{onResize:this.handleNavResize},{default:()=>(z(),x(`div`,{class:L(`${e}-tabs-nav-scroll-wrapper`),ref:`scrollWrapperElRef`},[[`top`,`bottom`].includes(M)?(z(),j(Te,{key:0,ref:`xScrollInstRef`,onScroll:this.handleScroll},{default:A},1032,[`onScroll`])):(z(),x(`div`,{key:1,class:L(`${e}-tabs-nav-y-scroll`),onScroll:this.handleScroll,ref:`yScrollElRef`},[W(()=>A())],42,[`onScroll`]))],2))},1032,[`onResize`])),W(()=>g&&h&&(z(),j(Ne,{mergedClsPrefix:e,type:`next`,vertical:M===`left`||M===`right`,disabled:m,rtl:!!y,theme:v.peers.Button,themeOverrides:v.peerOverrides.Button,onClick:_},null,8,[`mergedClsPrefix`,`vertical`,`disabled`,`rtl`,`theme`,`themeOverrides`,`onClick`])))],64)),i&&a&&D?(z(),x(f,{key:2},[W(()=>Re(a,!0))],64)):W(()=>null),W(()=>o(C,t=>t&&(z(),x(`div`,{class:L(`${e}-tabs-nav__suffix`)},[W(()=>t)],2))))],2),W(()=>E&&(this.animated&&(M===`top`||M===`bottom`)?(z(),x(`div`,{key:1,ref:`tabsPaneWrapperRef`,style:r(d),class:L([`${e}-tabs-pane-wrapper`,u])},[W(()=>Le(w,this.mergedValue,this.renderedNames,this.onAnimationBeforeLeave,this.onAnimationEnter,this.onAnimationAfterEnter,this.animationDirection))],6)):Le(w,this.mergedValue,this.renderedNames)))],6)}});function Le(e,t,n,r,i,a,o){let s=[];return e.forEach(e=>{let{name:r,displayDirective:i,"display-directive":a}=e.props,o=e=>i===e||a===e,c=t===r;if(e.key!==void 0&&(e.key=r),c||o(`show`)||o(`show:lazy`)&&n.has(r)){n.has(r)||n.add(r);let t=!o(`if`);s.push(t?y(e,[[O,c]]):e)}}),o?(z(),j(A,{name:`${o}-transition`,onBeforeLeave:r,onEnter:i,onAfterEnter:a},{default:()=>s},1032,[`name`,`onBeforeLeave`,`onEnter`,`onAfterEnter`])):s}function Re(e,t){return z(),j(je,{ref:`addTabInstRef`,key:`__addable`,name:`__addable`,internalCreatedByPane:!0,internalAddable:!0,internalLeftPadded:t,disabled:typeof e==`object`&&e.disabled},null,8,[`internalLeftPadded`,`disabled`])}function ze(e){let t=le(e);return t.props?t.props.internalLeftPadded=!0:t.props={internalLeftPadded:!0},t}function Be(e){return Array.isArray(e.dynamicProps)?e.dynamicProps.includes(`internalLeftPadded`)||e.dynamicProps.push(`internalLeftPadded`):e.dynamicProps=[`internalLeftPadded`],e}var Ve={class:`na-page`},He={key:0,role:`alert`,class:`na-field-error`},Ue={key:1,class:`na-muted`},We={class:`na-queues`},Ge=[`aria-pressed`,`onClick`],Ke={class:`na-queue-name`},qe={class:`na-muted`},Je={class:`na-counts`},Ye={class:`na-muted`},Xe={key:2,class:`na-crud`},Ze={class:`na-throughput`},Qe={key:0},$e={key:1,class:`na-muted`},et=[`aria-label`],tt=[`x`,`y`,`width`,`height`],nt=[`x`,`y`,`width`,`height`],rt={key:0,class:`na-bulk`,style:{margin:`8px 0`}},it=5e3,at=xe(J({__name:`QueuesView`,props:{tool:{}},setup(e){let t=[`pending`,`delayed`,`running`,`failed`],n=e;B.value=n.tool.label;let r=$(),a=ye(),o=h([]),s=h(!1),c=h(null),l=h(null),u=h(null),p=h(`pending`),g=h([]),_=h([]),v=h(!1),y=null,b=!0,w=n.tool.endpoint.replace(/\/$/,``),T=d(()=>o.value.find(e=>e.name===u.value)??null);function E(e){if(e===null||e===``)return``;let t=typeof e==`number`?new Date(e<1e12?e*1e3:e):new Date(e);return Number.isNaN(t.getTime())?String(e):t.toLocaleString(void 0,{dateStyle:`short`,timeStyle:`medium`})}async function O(){if(u.value===null){g.value=[];return}let e=`${w}/${encodeURIComponent(u.value)}/jobs?state=${p.value}&limit=50`,t=await H(`GET`,e);g.value=t.data;let n=new Set(t.data.map(e=>e.id));_.value=_.value.filter(e=>n.has(e))}async function A(){try{let e=await H(`GET`,w);o.value=e.queues,s.value=e.canManage,c.value=e.generatedAt,u.value!==null&&e.queues.some(e=>e.name===u.value)||(u.value=e.queues[0]?.name??null),await O(),l.value=null}catch(e){l.value=e instanceof Error?e.message:String(e)}}function j(){y!==null&&(clearTimeout(y),y=null)}async function M(){j(),b&&document.visibilityState===`visible`&&(await A(),b&&document.visibilityState===`visible`&&(y=setTimeout(M,it)))}function P(){document.visibilityState===`visible`?M():j()}oe(()=>{document.addEventListener(`visibilitychange`,P),M()}),ne(()=>{b=!1,j(),document.removeEventListener(`visibilitychange`,P)}),D([u,p],()=>{_.value=[],O().catch(e=>{l.value=e instanceof Error?e.message:String(e)})});async function ee(e,t,n,i){if(T.value!==null){v.value=!0;try{let a=await H(e,`${w}/${encodeURIComponent(T.value.name)}${t}`,n);r.success(K(i===`retried`?`queue_retried`:`queue_forgotten`,{count:a[i]??0})),_.value=[],await A()}catch(e){r.error(e instanceof de?e.message:String(e))}finally{v.value=!1}}}let I=e=>ee(`POST`,`/failed/${encodeURIComponent(e)}/retry`,void 0,`retried`),te=e=>ee(`DELETE`,`/failed/${encodeURIComponent(e)}`,void 0,`forgotten`);function L(e,t){let n=t?{all:!0}:{ids:_.value},r=()=>ee(`POST`,`/failed/${e}`,n,e===`retry`?`retried`:`forgotten`);e===`retry`&&!t?r():a.warning({title:K(e===`retry`?`queue_retry_all`:t?`queue_forget_all`:`queue_forget`),content:K(t?`queue_confirm_all`:`queue_confirm_selected`,{count:_.value.length}),positiveText:K(`confirm`),negativeText:K(`cancel`),onPositiveClick:r})}let re=d(()=>{let e=[],t=p.value===`failed`;return t&&s.value&&e.push({type:`selection`}),e.push({title:K(`queue_job_id`),key:`id`,width:120,ellipsis:{tooltip:!0},render:e=>q(`span`,{class:`na-mono`},e.id)},{title:K(`queue_job_name`),key:`name`,minWidth:160,ellipsis:{tooltip:!0},render:e=>e.name??``},{title:K(`queue_attempts`),key:`attempts`,width:100,render:e=>e.maxAttempts===null?String(e.attempts):`${e.attempts} / ${e.maxAttempts}`}),t?(e.push({title:K(`queue_failed_at`),key:`failedAt`,width:190,render:e=>E(e.failedAt)},{title:K(`queue_failure`),key:`failure`,minWidth:220,ellipsis:{tooltip:!0},render:e=>q(`span`,{class:`na-mono`},e.failure??``)}),s.value&&e.push({title:K(`actions`),key:`actions`,width:170,render:e=>q(`div`,{class:`na-bulk`},[q(S,{size:`tiny`,disabled:v.value,onClick:()=>I(e.id)},{default:()=>K(`queue_retry`)}),q(S,{size:`tiny`,type:`error`,ghost:!0,disabled:v.value,onClick:()=>te(e.id)},{default:()=>K(`queue_forget`)})])})):e.push({title:p.value===`running`?K(`queue_lease_until`):K(`queue_available_at`),key:`when`,width:200,render:e=>E(p.value===`running`?e.leaseUntil:e.availableAt)}),e}),ie=d(()=>{let e=T.value?.throughput.series??[],t=Math.max(1,...e.map(e=>e.processed+e.failed)),n=600/Math.max(e.length,60);return e.map((e,r)=>{let i=e.processed/t*46,a=e.failed/t*46;return{x:r*n+1,width:Math.max(n-2,1),ok:i,ko:a,label:`${E(e.t)}: ${e.processed} / ${e.failed}`}})}),V=e=>`${K(`queue_${e}`)} (${T.value?.counts[e]??0})`;return(e,n)=>(z(),x(`section`,Ve,[l.value===null?F(``,!0):(z(),x(`p`,He,k(l.value),1)),o.value.length===0&&l.value===null?(z(),x(`p`,Ue,k(m(K)(`queue_none`)),1)):F(``,!0),N(`div`,We,[(z(!0),x(f,null,Q(o.value,e=>(z(),x(`button`,{key:e.name,type:`button`,class:C([`na-queue`,{active:e.name===u.value}]),"aria-pressed":e.name===u.value,onClick:t=>u.value=e.name},[N(`span`,Ke,[R(k(e.name)+` `,1),N(`span`,qe,k(e.driver),1)]),N(`span`,Je,[(z(),x(f,null,Q(t,t=>N(`span`,{key:t,class:`na-count`},[N(`strong`,{class:C({"na-field-error":t===`failed`&&e.counts.failed>0})},k(e.counts[t]),3),N(`span`,Ye,k(m(K)(`queue_${t}`)),1)])),64))])],10,Ge))),128))]),T.value===null?F(``,!0):(z(),x(`div`,Xe,[N(`div`,Ze,[N(`span`,null,k(m(K)(`queue_processed_hour`,{count:T.value.throughput.processed})),1),N(`span`,null,k(m(K)(`queue_failed_hour`,{count:T.value.throughput.failed})),1),N(`span`,null,k(m(K)(`queue_per_minute`,{count:T.value.throughput.perMinute.toFixed(1)})),1),T.value.throughput.avgMs===null?F(``,!0):(z(),x(`span`,Qe,k(m(K)(`queue_avg_ms`,{ms:Math.round(T.value.throughput.avgMs)})),1)),c.value===null?F(``,!0):(z(),x(`span`,$e,k(m(K)(`queue_updated`,{time:E(c.value)})),1))]),(z(),x(`svg`,{class:`na-bars`,viewBox:`0 0 600 48`,preserveAspectRatio:`none`,role:`img`,"aria-label":m(K)(`queue_series`)},[(z(!0),x(f,null,Q(ie.value,(e,t)=>(z(),x(`g`,{key:t},[N(`title`,null,k(e.label),1),N(`rect`,{class:`ok`,x:e.x,y:48-e.ok-e.ko,width:e.width,height:e.ok},null,8,tt),N(`rect`,{class:`ko`,x:e.x,y:48-e.ko,width:e.width,height:e.ko},null,8,nt)]))),128))],8,et)),Y(m(Ie),{value:p.value,"onUpdate:value":n[0]||=e=>p.value=e,type:`line`},{default:i(()=>[(z(),x(f,null,Q(t,e=>Y(m(je),{key:e,name:e},{default:i(()=>[R(k(V(e)),1)]),_:2},1032,[`name`])),64))]),_:1},8,[`value`]),p.value===`failed`&&s.value?(z(),x(`div`,rt,[Y(m(S),{size:`small`,disabled:v.value||_.value.length===0,onClick:n[1]||=e=>L(`retry`,!1)},{default:i(()=>[R(k(m(K)(`queue_retry_selected`)),1)]),_:1},8,[`disabled`]),Y(m(S),{size:`small`,disabled:v.value||_.value.length===0,onClick:n[2]||=e=>L(`forget`,!1)},{default:i(()=>[R(k(m(K)(`queue_forget_selected`)),1)]),_:1},8,[`disabled`]),Y(m(S),{size:`small`,disabled:v.value||T.value.counts.failed===0,onClick:n[3]||=e=>L(`retry`,!0)},{default:i(()=>[R(k(m(K)(`queue_retry_all`)),1)]),_:1},8,[`disabled`]),Y(m(S),{size:`small`,type:`error`,ghost:``,disabled:v.value||T.value.counts.failed===0,onClick:n[4]||=e=>L(`forget`,!0)},{default:i(()=>[R(k(m(K)(`queue_forget_all`)),1)]),_:1},8,[`disabled`])])):F(``,!0),Y(m(ve),{"checked-row-keys":_.value,"onUpdate:checkedRowKeys":n[5]||=e=>_.value=e,columns:re.value,data:g.value,"row-key":e=>e.id,size:`small`,bordered:!1},null,8,[`checked-row-keys`,`columns`,`data`,`row-key`])]))]))}}),[[`__scopeId`,`data-v-a696dff8`]]);export{at as default};