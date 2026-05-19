const mongoose = require('mongoose')
const job_post=new mongoose .Schema 
(
    title:{ type: string ,required :true},
    salary:{ type:Number, required: true}

    )
