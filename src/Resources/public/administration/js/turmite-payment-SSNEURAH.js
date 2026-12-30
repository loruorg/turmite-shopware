(()=>{var n=`<div class="turmite-api-test">
    <sw-button-process
        :is-loading="isLoading"
        :process-success="isSuccess"
        @click="test"
        @update:process-success="isSuccess = false"
    >
        {{ $tc('turmite-api-test.button') }}
    </sw-button-process>
</div>
`;var{Component:l,Mixin:h}=Shopware,a="TurmitePayment.config.";l.register("turmite-api-test",{template:n,inject:["systemConfigApiService"],mixins:[h.getByName("notification")],data(){return{isLoading:!1,isSuccess:!1}},computed:{settings(){let e=this.$parent;for(;e&&e.actualConfigData===void 0;)e=e.$parent;let t=e?.actualConfigData??{},s=t[e?.currentSalesChannelId]??{},i=r=>s[a+r]||t.null?.[a+r]||"";return{serverUrl:i("serverUrl"),apiKey:i("apiKey")}}},methods:{async test(){this.isLoading=!0;try{let{httpClient:e}=this.systemConfigApiService,t=this.systemConfigApiService.getBasicHeaders(),{data:s}=await e.post("_action/turmite/test",this.settings,{headers:t});s.ok?(this.isSuccess=!0,this.createNotificationSuccess({title:this.$tc("turmite-api-test.title"),message:this.$tc("turmite-api-test.success")})):this.fail(s.reason,s.message)}catch(e){this.fail("server",e.message)}finally{this.isLoading=!1}},fail(e,t){this.createNotificationError({title:this.$tc("turmite-api-test.title"),message:this.$tc(`turmite-api-test.${e}`,0,{message:t})})}}});var c={"turmite-api-test":{button:"Test the connection",title:"Turmite",success:"The connection works. The URL and the API key are correct.",key:"The server refused the API key.",server:"The server did not answer as expected: {message}",settings:"Enter a full Turmite URL and an API key first."}};var o={"turmite-api-test":{button:"Verbindung testen",title:"Turmite",success:"Die Verbindung funktioniert. Die URL und der API-Schl\xFCssel sind richtig.",key:"Der Server hat den API-Schl\xFCssel abgelehnt.",server:"Der Server hat nicht wie erwartet geantwortet: {message}",settings:"Gib zuerst eine vollst\xE4ndige Turmite-URL und einen API-Schl\xFCssel ein."}};Shopware.Locale.extend("en-GB",c);Shopware.Locale.extend("de-DE",o);})();
