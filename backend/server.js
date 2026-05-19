const express =require('express')
const mongoose = require('mongoose')
const dotenv = require('dotenv')
mongoose.connect('mongodb+srv://santhoshkumar994355_db_user:l0jdAg4zQkr0wLFy@cluster0bouer.xoxl4de.mongodb.net/?appName=Cluster0bouer')
const cors = require('cors')
const app = express()

const port = 5000
app.use(cors())
app.listen(port,()=>{
    console.log(`server listen on ${port}`)
})